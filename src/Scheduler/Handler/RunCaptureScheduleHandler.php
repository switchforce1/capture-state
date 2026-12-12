<?php

declare(strict_types=1);

namespace App\Scheduler\Handler;

use App\Builder\SourceGroupCaptureBuilder;
use App\Builder\SourceGroupComparisonBuilder;
use App\Entity\CaptureSchedule;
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
    if (!$schedule instanceof CaptureSchedule || (!$message->manual && !$schedule->isEnabled())) {
      return;
    }
    $now = $this->clock->now();

    try {
      $groupSnapshot = new SourceGroupSnapshot()
        ->setSourceGroup($schedule->getSourceGroup())
        ->setName(sprintf('%s · %s', $schedule->getName(), $now->format('Y-m-d H:i')));
      ['snapshots' => $snapshots, 'errors' => $errors] = $this->captureBuilder->capture($groupSnapshot);

      if ($snapshots === []) {
        $schedule->recordRun(CaptureSchedule::STATUS_FAILED, $this->summary(0, $errors, null), null, $now);
        $this->entityManager->flush();

        return;
      }

      $this->entityManager->persist($groupSnapshot);
      foreach ($snapshots as $snapshot) {
        $this->entityManager->persist($snapshot);
      }
      $this->entityManager->flush();

      $comparisonCount = null;
      if ($schedule->isCompareWithPrevious()) {
        $comparisonCount = $this->compareWithPrevious($schedule, $groupSnapshot, $errors);
      }

      $schedule->recordRun(
        $errors === [] ? CaptureSchedule::STATUS_SUCCESS : CaptureSchedule::STATUS_PARTIAL,
        $this->summary(count($snapshots), $errors, $comparisonCount),
        $groupSnapshot,
        $now,
      );
      $this->entityManager->flush();
    } catch (\Throwable $exception) {
      $this->logger->error('Capture schedule {id} failed: {message}', [
        'id' => $message->scheduleId,
        'message' => $exception->getMessage(),
        'exception' => $exception,
      ]);
      if (!$this->entityManager->isOpen()) {
        throw $exception;
      }
      $schedule->recordRun(CaptureSchedule::STATUS_FAILED, $exception->getMessage(), null, $now);
      $this->entityManager->flush();
    }
  }

  /** @param list<string> $errors */
  private function compareWithPrevious(CaptureSchedule $schedule, SourceGroupSnapshot $current, array &$errors): int
  {
    $previous = $this->groupSnapshots->findPreviousWithSnapshots($current);
    if ($previous === null) {
      return 0;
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

    return count($comparisons);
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
