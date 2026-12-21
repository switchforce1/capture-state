<?php

declare(strict_types=1);

namespace App\Notification\Channel;

use App\Ai\AiComparison;
use App\Ai\AiUsage;
use App\Ai\AiProvider;
use App\Ai\ConnectorVault;
use App\Entity\CaptureSchedule;
use App\Entity\User;
use App\Repository\AiConnectorRepository;
use App\Repository\NotificationChannelRepository as Channels;
use App\Translation\UserRuntimeException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The daily or weekly digest of the e-mail channels that ask for one: the runs of the owner's
 * schedules since the last digest, by status, the problems first, and an optional synthesis by
 * the AI connector the channel chose. A digest that fails is recorded on its channel and never
 * stops the others.
 */
final class DigestSender
{
  /** Runs listed one by one in a digest; the others are only counted. */
  public const int MAX_LISTED = 30;
  /** Lines of each listed run's report. */
  public const int MESSAGE_LINES = 3;

  public const string AI_PROMPT = <<<'PROMPT'
    You summarise the monitoring report of Capture State for its user. You receive, as JSON, the runs
    of their capture schedules over a period: schedule name, status and message. Write 3 to 6 short
    sentences of plain text, no Markdown: what went wrong, which schedules need attention, what is
    stable. Use only the data given, invent nothing, and write in the language given as "locale".
    PROMPT;

  public function __construct(
    private readonly Channels $channels,
    private readonly ChannelSender $sender,
    private readonly ChannelMessageFactory $messages,
    private readonly TranslatorInterface $translator,
    private readonly ClockInterface $clock,
    private readonly LoggerInterface $logger,
    private readonly ?EntityManagerInterface $entityManager = null,
    private readonly ?AiConnectorRepository $connectors = null,
    private readonly ?ConnectorVault $vault = null,
    private readonly ?AiComparison $ai = null,
    private readonly ?AiUsage $usage = null,
  ) {
  }

  /** @return int the digests sent */
  public function sendAll(string $digest): int
  {
    $sent = 0;
    foreach ($this->channels->digestChannels($digest) as $channel) {
      $sent += $this->sendOne($channel, $digest) ? 1 : 0;
    }

    return $sent;
  }

  /**
   * @param array<string, mixed> $channel a row of digestChannels()
   *
   * @return bool whether a digest was sent: none when no run finished over the period
   */
  public function sendOne(array $channel, string $digest): bool
  {
    $now = $this->clock->now();
    $since = $channel['last_digest_at'] !== null
      ? new \DateTimeImmutable((string) $channel['last_digest_at'])
      : $now->modify($digest === Channels::DIGEST_WEEKLY ? '-7 days' : '-1 day');
    try {
      $runs = $this->channels->runsBetween((int) $channel['user_id'], $since, $now);
      if ($runs !== []) {
        $this->sender->send($channel, $this->message($channel, $digest, $runs, $since, $now));
        $this->channels->recordDelivery((int) $channel['id'], $now, null);
      }
      $this->channels->markDigest((int) $channel['id'], $now);

      return $runs !== [];
    } catch (\Throwable $exception) {
      $error = $exception instanceof UserRuntimeException
        ? $exception->trans($this->translator, (string) $channel['locale'])
        : $exception->getMessage();
      $this->logger->warning('Digest of notification channel {channel} not sent: {error}', ['channel' => $channel['id'], 'error' => $error]);
      try {
        $this->channels->recordDelivery((int) $channel['id'], $now, $error);
      } catch (\Throwable) {
        // In the log already.
      }

      return false;
    }
  }

  /**
   * @param array<string, mixed> $channel
   * @param list<array<string, mixed>> $runs
   */
  public function message(array $channel, string $digest, array $runs, \DateTimeImmutable $since, \DateTimeImmutable $until): ChannelMessage
  {
    $locale = (string) $channel['locale'];
    $t = fn (string $key, array $parameters = []): string => $this->translator->trans($key, $parameters, null, $locale);
    $byStatus = array_count_values(array_column($runs, 'status'));
    $problems = array_values(array_filter($runs, static fn (array $run): bool => $run['status'] !== CaptureSchedule::STATUS_SUCCESS));

    $lines = [$t('channel.summary.period', ['since' => $since->format('Y-m-d H:i'), 'until' => $until->format('Y-m-d H:i')]), ''];
    foreach ($byStatus as $status => $count) {
      $lines[] = sprintf('- %s : %d', $t('schedule.status.'.$status), $count);
    }
    $synthesis = $this->synthesis($channel, $runs, $locale);
    if ($synthesis !== null) {
      array_push($lines, '', $t('channel.summary.synthesis'), $synthesis);
    }
    $lines[] = '';
    if ($problems === []) {
      $lines[] = $t('channel.summary.no_problem');
    } else {
      $lines[] = $t('channel.summary.problems', ['count' => count($problems)]);
      foreach (array_slice(array_reverse($problems), 0, self::MAX_LISTED) as $run) {
        $lines[] = sprintf('- %s : %s (%s)', $run['name'], $t('schedule.status.'.$run['status']), substr((string) $run['finished_at'], 0, 16));
        // The first lines of its report: the counts, then what went wrong.
        foreach (array_slice(array_filter(array_map('trim', explode("\n", (string) $run['message']))), 0, self::MESSAGE_LINES) as $line) {
          $lines[] = '  '.mb_substr($line, 0, 300);
        }
        $lines[] = '  '.$this->messages->url('admin_capture_schedule_detail', ['entityId' => $run['schedule_id']]).'#run-'.$run['id'];
      }
      if (count($problems) > self::MAX_LISTED) {
        $lines[] = $t('channel.summary.more', ['count' => count($problems) - self::MAX_LISTED]);
      }
    }

    return new ChannelMessage(
      $t('channel.summary.subject_'.$digest, ['runs' => count($runs), 'problems' => count($problems)]),
      implode("\n", $lines),
      $this->messages->url('admin_capture_schedule_index'),
      $this->messages->event(ChannelMessageFactory::EVENT_DIGEST, ['runs' => count($runs), 'problems' => count($problems)]),
      $t('channel.message.open'),
    );
  }

  /**
   * The AI's reading of the period, with the connector the channel chose; null without one, or
   * when the provider fails: the digest goes without it.
   *
   * @param array<string, mixed> $channel
   * @param list<array<string, mixed>> $runs
   */
  private function synthesis(array $channel, array $runs, string $locale): ?string
  {
    $connectorId = $channel['digest_ai_connector_id'] === null ? null : (int) $channel['digest_ai_connector_id'];
    if ($connectorId === null || $this->entityManager === null || $this->connectors === null || $this->vault === null || $this->ai === null) {
      return null;
    }
    $owner = $this->entityManager->find(User::class, (int) $channel['user_id']);
    $item = $owner === null ? null : $this->connectors->activeKey($owner, $connectorId);
    if ($item === null) {
      return null;
    }
    $content = json_encode([
      'locale' => $locale,
      // The names, statuses and messages of the runs only: no capture content leaves for the digest.
      'runs' => array_map(static fn (array $run): array => [
        'schedule' => $run['name'],
        'status' => $run['status'],
        'finished_at' => $run['finished_at'],
        'message' => mb_substr((string) $run['message'], 0, 500),
      ], array_slice($runs, -200)),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    try {
      $complete = fn (): string => $this->ai->complete(AiProvider::from($item['provider']), $item['model'], $this->vault->open($item['sealed_key']), $content, self::AI_PROMPT);

      return trim($this->usage === null ? $complete() : $this->usage->within((int) $owner->getId(), $connectorId, AiUsage::FEATURE_DIGEST, null, $complete));
    } catch (\Throwable $exception) {
      $this->logger->warning('AI synthesis of the digest of channel {channel} failed: {error}', ['channel' => $channel['id'], 'error' => $exception->getMessage()]);

      return null;
    }
  }
}
