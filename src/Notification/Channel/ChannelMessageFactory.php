<?php

declare(strict_types=1);

namespace App\Notification\Channel;

use App\Entity\CaptureScheduleRun;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Writes what the channels send, in the language the schedule was saved in, with absolute links
 * (PASSWORD_RESET_BASE_URL, since the worker has no request to take the address from).
 */
final class ChannelMessageFactory
{
  public const string EVENT_RUN = 'schedule_run.finished';
  public const string EVENT_TEST = 'channel.test';
  public const string EVENT_DIGEST = 'digest';

  public function __construct(
    private readonly TranslatorInterface $translator,
    private readonly UrlGeneratorInterface $urls,
    private readonly ClockInterface $clock,
    #[Autowire(env: 'PASSWORD_RESET_BASE_URL')]
    private readonly string $baseUrl,
  ) {
  }

  public function forRun(CaptureScheduleRun $run): ChannelMessage
  {
    $schedule = $run->getSchedule();
    $locale = $schedule->getAiLocale();
    $status = $this->translator->trans('schedule.status.'.$run->getStatus(), [], null, $locale);
    $url = $this->url('admin_capture_schedule_detail', ['entityId' => $schedule->getUuid()]).'#run-'.$run->getUuid();

    return new ChannelMessage(
      $this->translator->trans('channel.message.run_subject', ['name' => (string) $schedule->getName(), 'status' => $status], null, $locale),
      trim((string) $run->getMessage()),
      $url,
      $this->event(self::EVENT_RUN, [
        'schedule' => ['id' => $schedule->getUuid(), 'name' => $schedule->getName(), 'target' => $schedule->getTargetType()],
        'run' => [
          'id' => $run->getUuid(),
          'status' => $run->getStatus(),
          'message' => $run->getMessage(),
          'started_at' => $run->getStartedAt()?->format(\DATE_ATOM),
          'finished_at' => $run->getFinishedAt()?->format(\DATE_ATOM),
          'url' => $url,
        ],
      ]),
      $this->translator->trans('channel.message.open', [], null, $locale),
    );
  }

  public function forTest(string $name, ?string $locale = null): ChannelMessage
  {
    return new ChannelMessage(
      $this->translator->trans('channel.message.test_subject', [], null, $locale),
      $this->translator->trans('channel.message.test_text', ['name' => $name], null, $locale),
      $this->url('admin_notification_channels_index'),
      $this->event(self::EVENT_TEST, ['channel' => ['name' => $name]]),
      $this->translator->trans('channel.message.open', [], null, $locale),
    );
  }

  /** @param array<string, mixed> $parameters */
  public function url(string $route, array $parameters = []): string
  {
    return rtrim($this->baseUrl, '/').$this->urls->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_PATH);
  }

  /**
   * @param array<string, mixed> $data
   *
   * @return array<string, mixed>
   */
  public function event(string $type, array $data): array
  {
    return [
      'event' => $type,
      // Each delivery has its own id: a receiver can ignore one it already handled.
      'id' => Uuid::v4()->toRfc4122(),
      'created_at' => $this->clock->now()->format(\DATE_ATOM),
      'data' => $data,
    ];
  }
}
