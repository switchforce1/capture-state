<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Repository\NotificationRepository;
use Psr\Log\LoggerInterface;

/**
 * Sends the report of a finished run to the schedule's owner as a persistent
 * notification, as their schedule asks (CaptureSchedule::notifiesOf()).
 * A notification that cannot be recorded never fails the run.
 */
final class ScheduleRunNotifier
{
  public function __construct(
    private readonly NotificationRepository $notifications,
    private readonly LoggerInterface $logger,
  ) {
  }

  /** @return bool whether a notification was recorded */
  public function notify(CaptureScheduleRun $run): bool
  {
    $schedule = $run->getSchedule();
    $owner = $schedule->getOwner();
    if ($owner?->getId() === null || !$schedule->notifiesOf($run->getStatus()) || in_array($run->getStatus(), [CaptureSchedule::STATUS_QUEUED, CaptureSchedule::STATUS_RUNNING], true)) {
      return false;
    }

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
}
