<?php

declare(strict_types=1);

namespace App\Notification\Channel;

use App\Ai\ConnectorVault;
use App\Http\CaptureHttpClient;
use App\Repository\OrganizationRepository;
use App\Repository\NotificationChannelRepository as Channels;
use App\Translation\UserRuntimeException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends a message to one channel: an e-mail through the Mailer, a POST of JSON otherwise (Slack,
 * Microsoft Teams and Discord incoming webhooks, or a webhook signed with HMAC-SHA256). The URLs go
 * through CaptureHttpClient, like captures: a channel never reaches the internal network.
 */
final class ChannelSender
{
  public const string SIGNATURE_HEADER = 'X-Capture-State-Signature';
  public const string TIMESTAMP_HEADER = 'X-Capture-State-Timestamp';
  public const string EVENT_HEADER = 'X-Capture-State-Event';
  public const string DELIVERY_HEADER = 'X-Capture-State-Delivery';
  public const int TIMEOUT_SECONDS = 10;
  /** Discord refuses a longer message. */
  public const int DISCORD_MAX_LENGTH = 2000;

  public function __construct(
    #[Autowire(service: CaptureHttpClient::class)]
    private readonly HttpClientInterface $client,
    private readonly MailerInterface $mailer,
    private readonly ConnectorVault $vault,
    private readonly ClockInterface $clock,
    #[Autowire(env: 'PASSWORD_RESET_FROM')]
    private readonly string $from,
    private readonly ?OrganizationRepository $organizations = null,
  ) {
  }

  /**
   * The signature of a webhook: what a receiver recomputes with the channel's secret to trust a call.
   * The timestamp is signed too, so that an old call cannot be replayed as a new one.
   */
  public static function signature(#[\SensitiveParameter] string $secret, int $timestamp, string $body): string
  {
    return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
  }

  public static function newSecret(): string
  {
    return 'whsec_'.bin2hex(random_bytes(24));
  }

  /**
   * @param array<string, mixed> $channel a row of NotificationChannelRepository::findSealed()
   *
   * @throws UserRuntimeException when the channel does not accept the message
   */
  public function send(array $channel, ChannelMessage $message): void
  {
    $target = $this->vault->open((string) $channel['sealed_target']);
    if ($channel['type'] === Channels::TYPE_EMAIL) {
      $this->email($target, $message);

      return;
    }

    $headers = ['Content-Type' => 'application/json', 'User-Agent' => 'CaptureState-Notifier/1'];
    $body = json_encode(match ($channel['type']) {
      Channels::TYPE_SLACK => $this->slack($message),
      Channels::TYPE_TEAMS => $this->teams($message),
      Channels::TYPE_DISCORD => $this->discord($message),
      Channels::TYPE_WEBHOOK => $message->event,
      default => throw new \InvalidArgumentException(sprintf('Unknown channel type "%s".', $channel['type'])),
    }, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($channel['type'] === Channels::TYPE_WEBHOOK) {
      $timestamp = $this->clock->now()->getTimestamp();
      $headers[self::EVENT_HEADER] = (string) ($message->event['event'] ?? '');
      $headers[self::DELIVERY_HEADER] = (string) ($message->event['id'] ?? '');
      $headers[self::TIMESTAMP_HEADER] = (string) $timestamp;
      if ($channel['sealed_secret'] !== null) {
        $headers[self::SIGNATURE_HEADER] = self::signature($this->vault->open((string) $channel['sealed_secret']), $timestamp, $body);
      }
    }

    try {
      // No redirect: the URL given is the one that receives the message, and nothing else.
      $status = $this->client->request('POST', $target, [
        'headers' => $headers,
        'body' => $body,
        'timeout' => self::TIMEOUT_SECONDS,
        'max_duration' => self::TIMEOUT_SECONDS,
        'max_redirects' => 0,
        // The network exceptions of the organizations of the channel's owner.
        'extra' => [CaptureHttpClient::EXCEPTIONS => isset($channel['user_id']) ? ($this->organizations?->networkExceptionsOf((int) $channel['user_id']) ?? []) : []],
      ])->getStatusCode();
    } catch (ExceptionInterface $exception) {
      $blocked = CaptureHttpClient::blockedTarget($exception);
      throw $blocked !== null
        ? new UserRuntimeException('channel.error.private_network', ['host' => $blocked['host']], $exception)
        : new UserRuntimeException('channel.error.delivery', ['details' => $exception->getMessage()], $exception);
    }
    if ($status < 200 || $status >= 300) {
      throw new UserRuntimeException('channel.error.delivery', ['details' => 'HTTP '.$status]);
    }
  }

  private function email(string $address, ChannelMessage $message): void
  {
    $text = $message->text.($message->url === null ? '' : "\n\n".$message->url);
    try {
      $this->mailer->send((new Email())->from($this->from)->to($address)->subject($message->subject)->text($text));
    } catch (\Throwable $exception) {
      throw new UserRuntimeException('channel.error.delivery', ['details' => $exception->getMessage()], $exception);
    }
  }

  /** @return array<string, mixed> */
  private function slack(ChannelMessage $message): array
  {
    $escape = static fn (string $text): string => strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
    $text = '*'.$escape($message->subject).'*';
    if ($message->text !== '') {
      $text .= "\n".$escape($message->text);
    }
    if ($message->url !== null) {
      $text .= "\n<".$message->url.'|'.$escape($message->linkLabel).'>';
    }

    return ['text' => $text];
  }

  /** An Adaptive Card, which the Workflows of Teams and its former connectors both accept. */
  private function teams(ChannelMessage $message): array
  {
    $card = [
      '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
      'type' => 'AdaptiveCard',
      'version' => '1.4',
      'body' => [
        ['type' => 'TextBlock', 'text' => $message->subject, 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true],
        ['type' => 'TextBlock', 'text' => $message->text, 'wrap' => true],
      ],
    ];
    if ($message->url !== null) {
      $card['actions'] = [['type' => 'Action.OpenUrl', 'title' => $message->linkLabel, 'url' => $message->url]];
    }

    return ['type' => 'message', 'attachments' => [['contentType' => 'application/vnd.microsoft.card.adaptive', 'content' => $card]]];
  }

  /** @return array<string, mixed> */
  private function discord(ChannelMessage $message): array
  {
    $link = $message->url === null ? '' : "\n".$message->url;
    $text = '**'.$message->subject."**\n".$message->text;
    $room = self::DISCORD_MAX_LENGTH - mb_strlen($link);
    if (mb_strlen($text) > $room) {
      $text = mb_substr($text, 0, $room - 1).'…';
    }

    // No mention from a report: @everyone in a message stays text.
    return ['content' => $text.$link, 'allowed_mentions' => ['parse' => []]];
  }
}
