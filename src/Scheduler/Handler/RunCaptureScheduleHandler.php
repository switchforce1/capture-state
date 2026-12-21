<?php

declare(strict_types=1);

namespace App\Scheduler\Handler;

use App\Ai\ScheduledAnalysis;
use App\Builder\SourceGroupCaptureBuilder;
use App\Check\ScheduleChecker;
use App\Builder\SourceGroupComparisonBuilder;
use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Comparison;
use App\Entity\Environment;
use App\Entity\Snapshot;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\ScenarioRun;
use App\Entity\WebJourneyRun;
use App\Journey\JourneyLauncher;
use App\Journey\JourneyTester;
use App\Notification\ScheduleRunNotifier;
use App\Repository\ScenarioRunRepository;
use App\Repository\WebJourneyRunRepository;
use App\Scenario\ScenarioExecutor;
use App\Scenario\ScenarioLauncher;
use App\Repository\SnapshotRepository;
use App\Repository\SourceGroupSnapshotRepository;
use App\Scheduler\Message\RunCaptureSchedule;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Runs one schedule: a new capture of its collection or source, then a
 * comparison with the previous capture, the chosen reference or another source captured by the same run, the
 * verifications of each capture and, when asked, an AI analysis of each comparison. Failures are recorded on the
 * schedule instead of being retried, since a retry would capture again. The owner gets the report of each finished
 * run as a notification, as the schedule asks. A journey or scenario schedule runs it instead, like the button of
 * its page: the test or the run is kept in its history.
 */
#[AsMessageHandler]
final class RunCaptureScheduleHandler
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly SourceGroupCaptureBuilder $captureBuilder,
    private readonly SourceGroupComparisonBuilder $comparisonBuilder,
    private readonly SourceGroupSnapshotRepository $groupSnapshots,
    private readonly SnapshotRepository $snapshots,
    private readonly ClockInterface $clock,
    private readonly LoggerInterface $logger,
    private readonly TranslatorInterface $translator,
    private readonly ScheduleChecker $checker,
    private readonly ScheduledAnalysis $analysis,
    private readonly ScheduleRunNotifier $notifier,
    private readonly JourneyTester $tester,
    private readonly WebJourneyRunRepository $journeyRuns,
    private readonly ScenarioExecutor $scenarios,
    private readonly ScenarioRunRepository $scenarioRuns,
  ) {
  }

  /** The capture of the other environment, for a schedule comparing two of them. */
  private SourceGroupSnapshot|Snapshot|null $comparedCapture = null;

  public function __invoke(RunCaptureSchedule $message): void
  {
    $this->comparedCapture = null;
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
      if ($schedule->isJourneyTarget()) {
        $this->testJourney($run, $schedule, $now);

        return;
      }
      if ($schedule->isScenarioTarget()) {
        $this->runScenario($run, $schedule, $now);

        return;
      }
      [$capture, $snapshots, $errors] = $schedule->isSourceTarget()
        ? $this->captureSource($schedule)
        : $this->captureCollection($schedule, $now);

      if ($capture === null) {
        $this->finish($run, CaptureSchedule::STATUS_FAILED, $this->summary(0, $errors, null));

        return;
      }

      $comparisonCount = null;
      $comparison = null;
      $comparisons = [];
      if ($schedule->getComparisonMode() !== CaptureSchedule::COMPARE_NONE) {
        [$comparisonCount, $comparison, $comparisons] = $this->compare($schedule, $capture, $snapshots, $errors);
        // Only what is left once the comparison rules are applied counts as a change.
        $changed = count(array_filter($comparisons, static fn (Comparison $item): bool => $item->isChanged()));
        $run->setChangedComparisons($changed);
        $run->setBreakingChanges(array_sum(array_map(static fn (Comparison $item): int => (int) $item->getBreakingChanges(), $comparisons)));
      }

      $checks = $this->checker->check($schedule, $snapshots);
      $run->setCheckResults($checks);

      $analysed = null;
      if ($schedule->isAiAnalysis() && $comparisons !== []) {
        [$analysed, $aiErrors] = $this->analysis->analyze($schedule, $comparisons);
        $run->setAiAnalyses($analysed);
        array_push($errors, ...$aiErrors);
      }

      $failedChecks = $run->getFailedChecks();
      $status = match (true) {
        $failedChecks > 0 => CaptureSchedule::STATUS_CHECKS_FAILED,
        $errors === [] => CaptureSchedule::STATUS_SUCCESS,
        default => CaptureSchedule::STATUS_PARTIAL,
      };
      $summary = $this->summary(count($snapshots), $errors, $comparisonCount, $analysed, $checks === [] ? null : [count($checks) - $failedChecks, count($checks)], $run->getChangedComparisons());
      $this->finish($run, $status, $summary, $capture, $comparison);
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

  /** Records the outcome in the history and as the schedule's last run, then reports it to the owner. */
  private function finish(CaptureScheduleRun $run, string $status, string $message, SourceGroupSnapshot|Snapshot|null $capture = null, SourceGroupComparison|Comparison|null $comparison = null): void
  {
    $run->finish($status, $message, $this->clock->now(), $capture, $comparison);
    $run->getSchedule()->recordRun($status, $message, $capture, $run->getStartedAt() ?? $run->getQueuedAt());
    $this->entityManager->flush();
    $this->notifier->notify($run);
  }

  /**
   * Tests the journey as its owner, in the language the schedule was saved in.
   * A passed journey is a success, a failed one counts as failed verifications.
   */
  private function testJourney(CaptureScheduleRun $run, CaptureSchedule $schedule, \DateTimeImmutable $now): void
  {
    $journey = $schedule->getWebJourney();
    if ($journey === null) {
      $this->finish($run, CaptureSchedule::STATUS_FAILED, $this->translator->trans('error.schedule_journey_required'));

      return;
    }
    // A test started by hand is still running: two browsers on the same journey would act on the site twice.
    if ($this->journeyRuns->hasActive($journey, $now->modify(JourneyLauncher::STALE_AFTER))) {
      $this->finish($run, CaptureSchedule::STATUS_FAILED, $this->translator->trans('schedule.journey_busy'));

      return;
    }

    $test = new WebJourneyRun($journey, $schedule->getOwner(), $now, $schedule->getAiLocale())->setSchedule($schedule);
    $this->entityManager->persist($test);
    $run->setJourneyRun($test);
    $this->entityManager->flush();
    $this->tester->test($test);

    $status = match ($test->getStatus()) {
      WebJourneyRun::STATUS_PASSED => CaptureSchedule::STATUS_SUCCESS,
      WebJourneyRun::STATUS_FAILED => CaptureSchedule::STATUS_CHECKS_FAILED,
      default => CaptureSchedule::STATUS_FAILED,
    };
    $this->finish($run, $status, $this->journeySummary($test));
  }

  /** Runs the scenario as the schedule's owner; like a journey, a failed scenario counts as failed verifications. */
  private function runScenario(CaptureScheduleRun $run, CaptureSchedule $schedule, \DateTimeImmutable $now): void
  {
    $scenario = $schedule->getScenario();
    if ($scenario === null) {
      $this->finish($run, CaptureSchedule::STATUS_FAILED, $this->translator->trans('error.schedule_scenario_required'));

      return;
    }
    if ($this->scenarioRuns->hasActive($scenario, $now->modify(ScenarioLauncher::STALE_AFTER))) {
      $this->finish($run, CaptureSchedule::STATUS_FAILED, $this->translator->trans('schedule.scenario_busy'));

      return;
    }

    $scenarioRun = new ScenarioRun($scenario, $schedule->getOwner(), $now, $schedule->getAiLocale())->setSchedule($schedule);
    $this->entityManager->persist($scenarioRun);
    $run->setScenarioRun($scenarioRun);
    $this->entityManager->flush();
    $this->scenarios->execute($scenarioRun);

    $status = match ($scenarioRun->getStatus()) {
      ScenarioRun::STATUS_PASSED => CaptureSchedule::STATUS_SUCCESS,
      ScenarioRun::STATUS_FAILED => CaptureSchedule::STATUS_CHECKS_FAILED,
      default => CaptureSchedule::STATUS_FAILED,
    };
    $tally = $scenarioRun->getTally();
    $lines = [$this->translator->trans('schedule.summary_scenario', ['status' => $scenarioRun->getStatus()] + $tally)];
    if ($scenarioRun->getError() !== null) {
      $lines[] = $this->message($scenarioRun->getError());
    }
    // The steps that did not pass, and why.
    foreach ($scenarioRun->getSteps() as $step) {
      if (in_array($step['status'], [ScenarioRun::STATUS_FAILED, ScenarioRun::STATUS_ERROR], true)) {
        $reason = $step['message'] !== null ? $this->message($step['message']) : ($step['status_code'] !== null ? 'HTTP '.$step['status_code'] : null);
        $lines[] = sprintf('%d. %s%s', $step['position'], $step['label'] ?? '?', $reason === null ? '' : ' — '.$reason);
      }
    }
    $this->finish($run, $status, implode("\n", $lines));
  }

  /** The outcome and number of steps, then why it failed. */
  private function journeySummary(WebJourneyRun $test): string
  {
    $lines = [$this->translator->trans('schedule.summary_journey', ['status' => $test->getStatus(), 'count' => count($test->getSteps())])];
    $reason = JourneyTester::reason($test);
    if ($reason !== null) {
      $lines[] = $this->message($reason);
    }

    return implode("\n", $lines);
  }

  /** A translation key of the application, as admin/journey/_error.html.twig shows them, or a message as it is. */
  private function message(string $message): string
  {
    foreach (['journey.error.', 'scenario.error.', 'error.'] as $prefix) {
      if (str_starts_with($message, $prefix)) {
        return $this->translator->trans($message);
      }
    }

    return $message;
  }

  /**
   * Captures the collection in the schedule's environment and, to compare two
   * environments, in the other one right after; the run keeps the first capture.
   *
   * @return array{?SourceGroupSnapshot, list<Snapshot>, list<string>}
   */
  private function captureCollection(CaptureSchedule $schedule, \DateTimeImmutable $now): array
  {
    [$groupSnapshot, $snapshots, $errors] = $this->captureCollectionIn($schedule, $now, $schedule->getEnvironment());
    if ($schedule->comparesEnvironments() && $schedule->getComparedEnvironment() !== null) {
      [$other, $otherSnapshots, $otherErrors] = $this->captureCollectionIn($schedule, $now, $schedule->getComparedEnvironment());
      $this->comparedCapture = $other;
      array_push($snapshots, ...$otherSnapshots);
      array_push($errors, ...$otherErrors);
      $groupSnapshot ??= $other;
    }

    return [$groupSnapshot, $snapshots, $errors];
  }

  /** @return array{?SourceGroupSnapshot, list<Snapshot>, list<string>} */
  private function captureCollectionIn(CaptureSchedule $schedule, \DateTimeImmutable $now, ?Environment $environment): array
  {
    $groupSnapshot = new SourceGroupSnapshot()
      ->setSourceGroup($schedule->getSourceGroup())
      ->setEnvironment($environment);
    ['snapshots' => $snapshots, 'errors' => $errors] = $this->captureBuilder->capture($groupSnapshot);
    $groupSnapshot->setName(implode(' · ', array_filter([$schedule->getName(), $groupSnapshot->getEnvironmentName(), $now->format('Y-m-d H:i')])));
    if ($snapshots === []) {
      return [null, [], $errors];
    }

    $this->entityManager->persist($groupSnapshot);
    foreach ($snapshots as $snapshot) {
      $this->entityManager->persist($snapshot);
    }
    $this->entityManager->flush();

    return [$groupSnapshot, $snapshots, $errors];
  }

  /**
   * Captures the source and, to compare two sources, the other one right after.
   * The run keeps the capture of its source or, when that one failed, the other's.
   *
   * @return array{?Snapshot, list<Snapshot>, list<string>}
   */
  private function captureSource(CaptureSchedule $schedule): array
  {
    ['snapshots' => $snapshots, 'errors' => $errors] = $this->captureBuilder->captureSources(array_filter([
      $schedule->getSource(),
      $schedule->comparesSources() ? $schedule->getComparedSource() : null,
    ]), $schedule->getEnvironment());
    // The same source in the other environment, compared with the first capture.
    if ($schedule->comparesEnvironments() && $schedule->getComparedEnvironment() !== null && $schedule->getSource() !== null) {
      ['snapshots' => $other, 'errors' => $otherErrors] = $this->captureBuilder->captureSources([$schedule->getSource()], $schedule->getComparedEnvironment());
      $this->comparedCapture = $other[0] ?? null;
      array_push($snapshots, ...$other);
      array_push($errors, ...$otherErrors);
    }
    foreach ($snapshots as $snapshot) {
      $this->entityManager->persist($snapshot);
    }
    $this->entityManager->flush();

    return [$snapshots[0] ?? null, $snapshots, $errors];
  }

  /**
   * Compares the new capture with the chosen reference, with the previous capture
   * or, as the first capture, with the one of the other source.
   *
   * @param list<Snapshot> $snapshots the captures of this run
   * @param list<string>   $errors
   *
   * @return array{int, SourceGroupComparison|Comparison|null, list<Comparison>}
   */
  private function compare(CaptureSchedule $schedule, SourceGroupSnapshot|Snapshot $current, array $snapshots, array &$errors): array
  {
    if ($schedule->comparesEnvironments()) {
      // The schedule's environment first, as in "staging against prod".
      $other = $this->comparedCapture;
      [$base, $current] = $other !== null && $other !== $current ? [$current, $other] : [null, $current];
      if ($base === null) {
        $errors[] = $this->translator->trans($schedule->getComparedEnvironment() === null ? 'schedule.compared_environment_deleted' : 'schedule.compared_environment_not_captured');
      }
    } elseif ($schedule->comparesSources()) {
      [$base, $current] = count($snapshots) === 2 ? $snapshots : [null, $current];
      if ($base === null) {
        $errors[] = $this->translator->trans($schedule->getComparedSource() === null ? 'schedule.compared_source_deleted' : 'schedule.compared_source_not_captured');
      }
    } elseif ($schedule->getComparisonMode() === CaptureSchedule::COMPARE_REFERENCE) {
      $base = $schedule->getReference();
      if ($base === null) {
        $errors[] = $this->translator->trans('schedule.reference_deleted');
      }
    } else {
      $base = $current instanceof Snapshot
        ? $this->snapshots->findPrevious($current)
        : $this->groupSnapshots->findPreviousWithSnapshots($current);
    }
    if ($base === null) {
      return [0, null, []];
    }

    $reason = sprintf('%s (#%d)', $schedule->getName(), $schedule->getId());
    if ($current instanceof Snapshot && $base instanceof Snapshot) {
      $result = $this->comparisonBuilder->buildComparison($base, $current, $reason);
      $comparisons = $result === null ? [] : [$result];
      $failed = $result === null ? 1 : 0;
    } else {
      $result = new SourceGroupComparison()
        ->setReason($reason)
        ->setSourceGroupSnapshot1($base)
        ->setSourceGroupSnapshot2($current);
      $this->entityManager->persist($result);
      ['comparisons' => $comparisons, 'failed' => $failed] = $this->comparisonBuilder->buildComparisons($result);
    }

    foreach ($comparisons as $comparison) {
      $this->entityManager->persist($comparison);
    }
    if ($failed > 0) {
      $errors[] = $this->translator->trans('schedule.summary_comparisons_failed', ['count' => $failed]);
    }
    $this->entityManager->flush();

    return [count($comparisons), $result, $comparisons];
  }

  /**
   * @param list<string>   $errors
   * @param array{int, int}|null $checks passed and total
   */
  private function summary(int $captured, array $errors, ?int $compared, ?int $analysed = null, ?array $checks = null, ?int $changed = null): string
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
