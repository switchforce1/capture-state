<?php

declare(strict_types=1);

namespace App\Scheduler\Handler;

use App\Entity\CaptureSchedule;
use App\Repository\CaptureScheduleRepository;
use App\Scheduler\Message\DispatchDueSchedules;
use App\Scheduler\Message\RunCaptureSchedule;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final class DispatchDueSchedulesHandler
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly CaptureScheduleRepository $schedules,
    private readonly MessageBusInterface $bus,
    private readonly ClockInterface $clock,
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
        $this->bus->dispatch(new RunCaptureSchedule($id));
        ++$queued;
      }
      $this->entityManager->flush();

      return $queued;
    });
  }
}
