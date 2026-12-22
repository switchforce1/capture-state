<?php

declare(strict_types=1);

namespace App\Scheduler;

use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Notification\ScheduleRunNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Ends a run: its status and report, in the history and as the schedule's last run, then the owner's
 * notification. Shared by the capture worker and, when the run asked for AI analyses, the AI worker.
 */
final class ScheduleRunFinisher
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly ClockInterface $clock,
    private readonly TranslatorInterface $translator,
    private readonly ScheduleRunNotifier $notifier,
  ) {
  }

  /** Records the outcome in the history and as the schedule's last run, then reports it to the owner. */
  public function finish(CaptureScheduleRun $run, string $status, string $message, SourceGroupSnapshot|Snapshot|null $capture = null, SourceGroupComparison|Comparison|null $comparison = null): void
  {
    $run->finish($status, $message, $this->clock->now(), $capture, $comparison);
    $run->getSchedule()->recordRun($status, $message, $capture, $run->getStartedAt() ?? $run->getQueuedAt());
    $this->entityManager->flush();
    $this->notifier->notify($run);
  }

  /**
   * Ends a run that captured something, with the capture and comparison it holds (CaptureScheduleRun::attach()):
   * failed checks first, then errors, make its status.
   *
   * @param list<string> $errors
   */
  public function complete(CaptureScheduleRun $run, int $captured, array $errors, ?int $compared, ?int $analysed): void
  {
    $checks = $run->getCheckResults();
    $failedChecks = $run->getFailedChecks();
    $status = match (true) {
      $failedChecks > 0 => CaptureSchedule::STATUS_CHECKS_FAILED,
      $errors === [] => CaptureSchedule::STATUS_SUCCESS,
      default => CaptureSchedule::STATUS_PARTIAL,
    };
    $summary = $this->summary($captured, $errors, $compared, $analysed, $checks === [] ? null : [count($checks) - $failedChecks, count($checks)], $run->getChangedComparisons());
    $this->finish($run, $status, $summary, $run->getGroupSnapshot() ?? $run->getSnapshot(), $run->getGroupComparison() ?? $run->getComparison());
  }

  /**
   * @param list<string>         $errors
   * @param array{int, int}|null $checks passed and total
   */
  public function summary(int $captured, array $errors, ?int $compared, ?int $analysed = null, ?array $checks = null, ?int $changed = null): string
  {
    $summary = $this->translator->trans('schedule.summary_captures', ['count' => $captured]);
    if ($compared !== null) {
      $summary .= ', '.$this->translator->trans('schedule.summary_comparisons', ['count' => $compared]);
      if ($compared > 0 && $changed !== null) {
        $summary .= ' ('.$this->translator->trans('schedule.summary_changed', ['count' => $changed]).')';
      }
    }
    if ($analysed !== null) {
      $summary .= ', '.$this->translator->trans('schedule.summary_analyses', ['count' => $analysed]);
    }
    if ($checks !== null) {
      $summary .= ', '.$this->translator->trans('schedule.summary_checks', ['passed' => $checks[0], 'total' => $checks[1]]);
    }

    return implode("\n", [$summary, ...$errors]);
  }
}
