<?php

declare(strict_types=1);

namespace App\Scheduler\Handler;

use App\Builder\SourceGroupCaptureBuilder;
use App\Builder\SourceGroupComparisonBuilder;
use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Repository\SourceGroupSnapshotRepository;
use App\Scheduler\Message\RunCaptureSchedule;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Runs one schedule: a new collection capture, then a comparison with the
 * previous capture of the same collection. Failures are recorded on the
 * schedule instead of being retried, since a retry would capture again.
 */
#[AsMessageHandler]
final class RunCaptureScheduleHandler
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly SourceGroupCaptureBuilder $captureBuilder,
    private readonly SourceGroupComparisonBuilder $comparisonBuilder,
    private readonly SourceGroupSnapshotRepository $groupSnapshots,
    private readonly ClockInterface $clock,
    private readonly LoggerInterface $logger,
    private readonly TranslatorInterface $translator,
  ) {
  }

  public function __invoke(RunCaptureSchedule $message): void
  {
    $schedule = $this->entityManager->find(CaptureSchedule::class, $message->scheduleId);
    if (!$schedule instanceof CaptureSchedule) {
      return;
    }
    $now = $this->clock->now();
    $run = $this->run($message, $schedule, $now);
    if ($run->getStatus() !== CaptureSchedule::STATUS_QUEUED) {
      // Delivered again: the worker stopped during this run. Capturing again would duplicate it.
      if ($run->getStatus() === CaptureSchedule::STATUS_RUNNING) {
        $this->finish($run, CaptureSchedule::STATUS_FAILED, $this->translator->trans('schedule.interrupted'));
      }

      return;
    }
    if (!$message->manual && !$schedule->isEnabled()) {
      $run->finish(CaptureSchedule::STATUS_CANCELLED, null, $now);
      $schedule->markAs(CaptureSchedule::STATUS_CANCELLED);
      $this->entityManager->flush();

      return;
    }
    $run->start($now);
    $schedule->markAs(CaptureSchedule::STATUS_RUNNING);
    $this->entityManager->flush();

    try {
      $groupSnapshot = new SourceGroupSnapshot()
        ->setSourceGroup($schedule->getSourceGroup())
        ->setName(sprintf('%s · %s', $schedule->getName(), $now->format('Y-m-d H:i')));
      ['snapshots' => $snapshots, 'errors' => $errors] = $this->captureBuilder->capture($groupSnapshot);

      if ($snapshots === []) {
        $this->finish($run, CaptureSchedule::STATUS_FAILED, $this->summary(0, $errors, null));

        return;
      }

      $this->entityManager->persist($groupSnapshot);
      foreach ($snapshots as $snapshot) {
        $this->entityManager->persist($snapshot);
      }
      $this->entityManager->flush();

      $comparisonCount = null;
      $groupComparison = null;
      if ($schedule->isCompareWithPrevious()) {
        [$comparisonCount, $groupComparison] = $this->compareWithPrevious($schedule, $groupSnapshot, $errors);
      }

      $this->finish(
        $run,
        $errors === [] ? CaptureSchedule::STATUS_SUCCESS : CaptureSchedule::STATUS_PARTIAL,
        $this->summary(count($snapshots), $errors, $comparisonCount),
        $groupSnapshot,
        $groupComparison,
      );
    } catch (\Throwable $exception) {
      $this->logger->error('Capture schedule {id} failed: {message}', [
        'id' => $message->scheduleId,
        'message' => $exception->getMessage(),
        'exception' => $exception,
      ]);
      if (!$this->entityManager->isOpen()) {
        throw $exception;
      }
      $this->finish($run, CaptureSchedule::STATUS_FAILED, $exception->getMessage());
    }
  }

  private function run(RunCaptureSchedule $message, CaptureSchedule $schedule, \DateTimeImmutable $now): CaptureScheduleRun
  {
    // "??": messages queued before the history existed have no run.
    $run = ($message->runId ?? null) === null ? null : $this->entityManager->find(CaptureScheduleRun::class, $message->runId);
    if ($run === null) {
      $run = new CaptureScheduleRun($schedule, $message->manual, $now);
      $this->entityManager->persist($run);
    }

    return $run;
  }

  /** Records the outcome in the history and as the schedule's last run. */
  private function finish(CaptureScheduleRun $run, string $status, string $message, ?SourceGroupSnapshot $groupSnapshot = null, ?SourceGroupComparison $groupComparison = null): void
  {
    $run->finish($status, $message, $this->clock->now(), $groupSnapshot, $groupComparison);
    $run->getSchedule()->recordRun($status, $message, $groupSnapshot, $run->getStartedAt() ?? $run->getQueuedAt());
    $this->entityManager->flush();
  }

  /**
   * @param list<string> $errors
   *
   * @return array{int, ?SourceGroupComparison}
   */
  private function compareWithPrevious(CaptureSchedule $schedule, SourceGroupSnapshot $current, array &$errors): array
  {
    $previous = $this->groupSnapshots->findPreviousWithSnapshots($current);
    if ($previous === null) {
      return [0, null];
    }

    $groupComparison = new SourceGroupComparison()
      ->setReason(sprintf('%s (#%d)', $schedule->getName(), $schedule->getId()))
      ->setSourceGroupSnapshot1($previous)
      ->setSourceGroupSnapshot2($current);
    $this->entityManager->persist($groupComparison);

    ['comparisons' => $comparisons, 'failed' => $failed] = $this->comparisonBuilder->buildComparisons($groupComparison);
    foreach ($comparisons as $comparison) {
      $this->entityManager->persist($comparison);
    }
    if ($failed > 0) {
      $errors[] = $this->translator->trans('schedule.summary_comparisons_failed', ['count' => $failed]);
    }
    $this->entityManager->flush();

    return [count($comparisons), $groupComparison];
  }

  /** @param list<string> $errors */
  private function summary(int $captured, array $errors, ?int $compared): string
  {
    $summary = $this->translator->trans('schedule.summary_captures', ['count' => $captured]);
    if ($compared !== null) {
      $summary .= ', '.$this->translator->trans('schedule.summary_comparisons', ['count' => $compared]);
    }

    return implode("\n", [$summary, ...$errors]);
  }
}
