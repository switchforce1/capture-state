<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Notification\Message\SendChannelAlert;
use App\Repository\NotificationChannelRepository;
use App\Repository\NotificationRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Sends the report of a finished run to the schedule's owner as a persistent
 * notification, as their schedule asks (CaptureSchedule::notifiesOf()), and
 * queues it for each of the schedule's channels (SendChannelAlert, on the captures queue).
 * A notification that cannot be recorded or sent never fails the run.
 */
final class ScheduleRunNotifier
{
  public function __construct(
    private readonly NotificationRepository $notifications,
    private readonly LoggerInterface $logger,
    private readonly ?NotificationChannelRepository $channels = null,
    private readonly ?MessageBusInterface $bus = null,
  ) {
  }

  /** @return bool whether a notification was recorded */
  public function notify(CaptureScheduleRun $run): bool
  {
    $schedule = $run->getSchedule();
    $owner = $schedule->getOwner();
    if ($owner?->getId() === null || !$schedule->notifiesOf($run->getStatus(), $run->getChangedComparisons() ?? 0) || in_array($run->getStatus(), [CaptureSchedule::STATUS_QUEUED, CaptureSchedule::STATUS_RUNNING], true)) {
      return false;
    }

    $this->queueChannels($run, $owner->getId());

    try {
      $this->notifications->add(
        $owner->getId(),
        NotificationRepository::TYPE_SCHEDULE_RUN,
        (string) $schedule->getName(),
        $run->getStatus(),
        $run->getMessage(),
        $schedule->getId(),
        $run->getId(),
      );

      return true;
    } catch (\Throwable $exception) {
      $this->logger->error('Notification of schedule run {run} failed: {message}', [
        'run' => $run->getId(),
        'message' => $exception->getMessage(),
        'exception' => $exception,
      ]);

      return false;
    }
  }

  /** Each channel apart, on the worker: a slow or failing channel delays nothing. */
  private function queueChannels(CaptureScheduleRun $run, int $ownerId): void
  {
    if ($this->channels === null || $this->bus === null || $run->getId() === null || $run->getSchedule()->getChannelIds() === []) {
      return;
    }
    try {
      foreach ($this->channels->enabledIds($ownerId, $run->getSchedule()->getChannelIds()) as $channelId) {
        $this->bus->dispatch(new SendChannelAlert($channelId, $run->getId()));
      }
    } catch (\Throwable $exception) {
      $this->logger->error('Channels of schedule run {run} not queued: {message}', [
        'run' => $run->getId(),
        'message' => $exception->getMessage(),
        'exception' => $exception,
      ]);
    }
  }
}
