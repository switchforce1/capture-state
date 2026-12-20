<?php

declare(strict_types=1);

namespace Tests\Unit\Notification;

use App\Ai\ConnectorVault;
use App\Http\CaptureHttpClient;
use App\Notification\Channel\ChannelMessage;
use App\Notification\Channel\ChannelSender;
use App\Notification\Channel\ChannelTarget;
use App\Repository\NotificationChannelRepository as Channels;
use App\Translation\UserRuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Tests\Support\UnitTester;

final class ChannelSenderCest
{
  private ConnectorVault $vault;
  /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
  private array $requests = [];
  /** @var list<RawMessage> */
  private array $mails = [];

  public function _before(): void
  {
    $this->vault = new ConnectorVault(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $this->requests = [];
    $this->mails = [];
  }

  public function postsToSlackTeamsAndDiscord(UnitTester $I): void
  {
    $sender = $this->sender();
    $message = $this->message();

    $sender->send($this->channel(Channels::TYPE_SLACK, 'https://hooks.slack.com/services/T/B/x'), $message);
    $sender->send($this->channel(Channels::TYPE_TEAMS, 'https://example.webhook.office.com/hook'), $message);
    $sender->send($this->channel(Channels::TYPE_DISCORD, 'https://discord.com/api/webhooks/1/x'), new ChannelMessage('Nightly', str_repeat('é', 3000), 'https://app.test/run', []));

    [$slack, $teams, $discord] = array_map(fn (array $request): array => json_decode($request['options']['body'], true), $this->requests);
    $I->assertSame('https://hooks.slack.com/services/T/B/x', $this->requests[0]['url']);
    $I->assertSame("*Nightly &lt;API&gt; : Échec*\n2 sources ont échoué\n<https://app.test/run|Open>", $slack['text']);
    $I->assertSame(0, $this->requests[0]['options']['max_redirects']);
    $card = $teams['attachments'][0]['content'];
    $I->assertSame('AdaptiveCard', $card['type']);
    $I->assertSame('Nightly <API> : Échec', $card['body'][0]['text']);
    $I->assertSame('https://app.test/run', $card['actions'][0]['url']);
    $I->assertSame(ChannelSender::DISCORD_MAX_LENGTH, mb_strlen($discord['content']));
    $I->assertStringEndsWith("…\nhttps://app.test/run", $discord['content']);
    $I->assertSame(['parse' => []], $discord['allowed_mentions']);
  }

  public function signsWebhooks(UnitTester $I): void
  {
    $secret = ChannelSender::newSecret();
    $this->sender()->send($this->channel(Channels::TYPE_WEBHOOK, 'https://receiver.example.test/hook', $secret), $this->message());

    $request = $this->requests[0];
    $headers = $this->headers($request['options']['headers']);
    $body = $request['options']['body'];
    $I->assertSame('1797681600', $headers['x-capture-state-timestamp']);
    $I->assertSame('schedule_run.finished', $headers['x-capture-state-event']);
    $I->assertSame('d1', $headers['x-capture-state-delivery']);
    // What a receiver computes with the secret it was shown.
    $I->assertSame('sha256='.hash_hmac('sha256', '1797681600.'.$body, $secret), $headers['x-capture-state-signature']);
    $I->assertSame(['event' => 'schedule_run.finished', 'id' => 'd1', 'data' => ['run' => ['status' => 'failed']]], json_decode($body, true));
    $I->assertStringStartsWith('whsec_', $secret);
    $I->assertNotSame($secret, ChannelSender::newSecret());
  }

  public function sendsEmails(UnitTester $I): void
  {
    $this->sender()->send($this->channel(Channels::TYPE_EMAIL, 'team@example.test'), $this->message());

    $I->assertCount(1, $this->mails);
    /** @var Email $mail */
    $mail = $this->mails[0];
    $I->assertSame('team@example.test', $mail->getTo()[0]->getAddress());
    $I->assertSame('Nightly <API> : Échec', $mail->getSubject());
    $I->assertSame("2 sources ont échoué\n\nhttps://app.test/run", $mail->getTextBody());
    $I->assertSame([], $this->requests);
  }

  public function reportsRefusedDeliveries(UnitTester $I): void
  {
    $failing = $this->sender(new MockResponse('nope', ['http_code' => 404]));
    $I->expectThrowable(new UserRuntimeException('channel.error.delivery', ['details' => 'HTTP 404']), fn () => $failing->send($this->channel(Channels::TYPE_SLACK, 'https://hooks.slack.com/services/x'), $this->message()));

    // Like captures, a channel never reaches the internal network.
    try {
      $this->sender()->send($this->channel(Channels::TYPE_WEBHOOK, 'http://169.254.169.254/latest/meta-data/'), $this->message());
      $I->fail('The internal network should be refused.');
    } catch (UserRuntimeException $exception) {
      $I->assertSame('channel.error.private_network', $exception->getMessage());
      $I->assertSame(['host' => '169.254.169.254'], $exception->getParameters());
    }
    $I->assertCount(1, $this->requests);
  }

  public function checksAndMasksAddresses(UnitTester $I): void
  {
    $I->assertNull(ChannelTarget::error(Channels::TYPE_EMAIL, 'team@example.test'));
    $I->assertSame('error.invalid_email', ChannelTarget::error(Channels::TYPE_EMAIL, 'team'));
    $I->assertSame('channel.target_required', ChannelTarget::error(Channels::TYPE_SLACK, ''));
    $I->assertNull(ChannelTarget::error(Channels::TYPE_SLACK, 'https://hooks.slack.com/services/T/B/x'));
    $I->assertSame('channel.url_slack', ChannelTarget::error(Channels::TYPE_SLACK, 'https://evil.test/services/x'));
    $I->assertSame('channel.url_https', ChannelTarget::error(Channels::TYPE_TEAMS, 'http://example.webhook.office.com/x'));
    $I->assertSame('channel.url_discord', ChannelTarget::error(Channels::TYPE_DISCORD, 'https://discord.com/channels/1'));
    $I->assertNull(ChannelTarget::error(Channels::TYPE_WEBHOOK, 'http://receiver.example.test/hook'));
    $I->assertSame('channel.url_invalid', ChannelTarget::error(Channels::TYPE_WEBHOOK, 'ftp://receiver.example.test/'));
    $I->assertSame('channel.url_invalid', ChannelTarget::error(Channels::TYPE_WEBHOOK, 'https://user:pass@receiver.example.test/'));

    $I->assertSame('t…@example.test', ChannelTarget::hint(Channels::TYPE_EMAIL, 'team@example.test'));
    $I->assertSame('https://hooks.slack.com/…ab12', ChannelTarget::hint(Channels::TYPE_SLACK, 'https://hooks.slack.com/services/T000/B000/secretab12'));
  }

  private function sender(?MockResponse $response = null): ChannelSender
  {
    $client = new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
      $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

      return $response ?? new MockResponse('ok');
    });
    $mailer = new class($this->mails) implements MailerInterface {
      /** @param list<RawMessage> $mails */
      public function __construct(private array &$mails)
      {
      }

      public function send(RawMessage $message, ?Envelope $envelope = null): void
      {
        $this->mails[] = $message;
      }
    };

    return new ChannelSender(
      new CaptureHttpClient($client, '', static fn (string $host): array => ['93.184.216.34']),
      $mailer,
      $this->vault,
      new MockClock('2026-12-19 12:00:00 UTC'),
      'no-reply@capture-state.test',
    );
  }

  /** @return array<string, mixed> */
  private function channel(string $type, string $target, ?string $secret = null): array
  {
    return [
      'id' => 1,
      'type' => $type,
      'sealed_target' => $this->vault->seal($target),
      'sealed_secret' => $secret === null ? null : $this->vault->seal($secret),
    ];
  }

  private function message(): ChannelMessage
  {
    return new ChannelMessage(
      'Nightly <API> : Échec',
      '2 sources ont échoué',
      'https://app.test/run',
      ['event' => 'schedule_run.finished', 'id' => 'd1', 'data' => ['run' => ['status' => 'failed']]],
      'Open',
    );
  }

  /**
   * @param list<string> $lines
   *
   * @return array<string, string>
   */
  private function headers(array $lines): array
  {
    $headers = [];
    foreach ($lines as $line) {
      [$name, $value] = explode(': ', $line, 2);
      $headers[strtolower($name)] = $value;
    }

    return $headers;
  }
}
