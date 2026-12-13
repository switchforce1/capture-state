<?php

declare(strict_types=1);

namespace App\Scheduler\Handler;

use App\Entity\CaptureSchedule;
use App\Repository\CaptureScheduleRepository;
use App\Scheduler\CaptureScheduleLauncher;
use App\Scheduler\LaunchOutcome;
use App\Scheduler\Message\DispatchDueSchedules;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class DispatchDueSchedulesHandler
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly CaptureScheduleRepository $schedules,
    private readonly CaptureScheduleLauncher $launcher,
    private readonly ClockInterface $clock,
    private readonly LoggerInterface $logger,
  ) {
  }

  /** @return int The number of runs queued. */
  public function __invoke(DispatchDueSchedules $message): int
  {
    $now = $this->clock->now();

    // The rows stay locked until the next runs are planned, so two workers never queue the same run.
    return $this->entityManager->wrapInTransaction(function () use ($now): int {
      $queued = 0;
      foreach ($this->schedules->lockDueIds($now) as $id) {
        $schedule = $this->entityManager->find(CaptureSchedule::class, $id);
        if (!$schedule instanceof CaptureSchedule) {
          continue;
        }
        // A missed run (worker stopped) is run once, then the next one is planned from now.
        $schedule->planNextRun($now);
        $outcome = $this->launcher->launch($schedule, manual: false);
        if ($outcome === LaunchOutcome::Queued) {
          ++$queued;
        } else {
          $this->logger->notice('Capture schedule {id} skipped: {reason}', ['id' => $id, 'reason' => $outcome->name]);
        }
      }
      $this->entityManager->flush();

      return $queued;
    });
  }
}
