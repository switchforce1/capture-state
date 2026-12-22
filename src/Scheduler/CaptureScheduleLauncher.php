<?php

declare(strict_types=1);

namespace App\Scheduler;

use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Repository\CaptureScheduleRunRepository;
use App\Scheduler\Message\RunCaptureSchedule;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Queues the runs, planned or manual. The schedule's row is locked meanwhile,
 * so a double click or a manual run at the planned time gives a single run.
 */
final class CaptureScheduleLauncher
{
  /**
   * A little under an hour: the tick is not to the second, and a run every 15
   * minutes must not be refused because the one an hour ago started late.
   */
  private const LIMIT_WINDOW = '-55 minutes';
  /** A run lost with its message (emptied queue) stops blocking after a day. */
  private const ACTIVE_WINDOW = '-1 day';

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly CaptureScheduleRunRepository $runs,
    private readonly MessageBusInterface $bus,
    private readonly ClockInterface $clock,
  ) {
  }

  /**
   * The queue of the schedule's runs: a journey or a scenario takes the browser for minutes,
   * so its runs go to the browser workers, away from the captures.
   */
  public static function transport(CaptureSchedule $schedule): string
  {
    return $schedule->isJourneyTarget() || $schedule->isScenarioTarget() ? 'browser' : 'captures';
  }

  public function launch(CaptureSchedule $schedule, bool $manual): LaunchOutcome
  {
    return $this->launchRun($schedule, $manual)[0];
  }

  /**
   * Like launch(), with the run queued, which the API returns for a pipeline to follow.
   *
   * @return array{LaunchOutcome, ?CaptureScheduleRun}
   */
  public function launchRun(CaptureSchedule $schedule, bool $manual): array
  {
    return $this->entityManager->wrapInTransaction(function () use ($schedule, $manual): array {
      $this->entityManager->lock($schedule, LockMode::PESSIMISTIC_WRITE);
      $now = $this->clock->now();
      if ($this->runs->hasActive($schedule, $now->modify(self::ACTIVE_WINDOW))) {
        return [LaunchOutcome::AlreadyActive, null];
      }
      $counted = [
        CaptureSchedule::STATUS_QUEUED, CaptureSchedule::STATUS_RUNNING,
        CaptureSchedule::STATUS_SUCCESS, CaptureSchedule::STATUS_PARTIAL, CaptureSchedule::STATUS_FAILED,
      ];
      if ($this->runs->countSince($schedule, $now->modify(self::LIMIT_WINDOW), $counted) >= CaptureSchedule::MAX_RUNS_PER_HOUR) {
        return [LaunchOutcome::LimitReached, null];
      }

      $run = new CaptureScheduleRun($schedule, $manual, $now);
      $schedule->markAs(CaptureSchedule::STATUS_QUEUED);
      $this->entityManager->persist($run);
      $this->entityManager->flush();
      // The queue shares the connection, so the message is committed with the run.
      $this->bus->dispatch(new RunCaptureSchedule($schedule->getId(), $manual, $run->getId()), [new TransportNamesStamp([self::transport($schedule)])]);

      return [LaunchOutcome::Queued, $run];
    });
  }
}
