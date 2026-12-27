<?php

declare(strict_types=1);

namespace App\Scenario;

use App\Builder\SnapshotBuilder;
use App\Entity\Scenario;
use App\Entity\ScenarioRun;
use App\Entity\ScenarioStep;
use App\Entity\WebJourneyRun;
use App\Journey\JourneyLauncher;
use App\Journey\JourneyTester;
use App\Repository\ScenarioRunRepository;
use App\Repository\WebJourneyRunRepository;
use App\Translation\UserMessageException;
use App\Translation\UserRuntimeException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Runs the steps of a scenario in order and records each result as it ends.
 * A journey is tested like with its own button, its test kept in its history;
 * a source is captured like with **Capture**. With a shared session, each
 * journey starts with the browser session the previous one left, and each
 * capture sends that session's cookies for its URL. A named step hands values
 * on to the next ones, {{steps.<step>.<name>}} (see StepExtractions): kept in
 * memory for the run only, never stored, masked in what is recorded. Used by RunScenarioHandler
 * for the runs started by hand and by RunCaptureScheduleHandler for the planned
 * ones. A failure is recorded rather than thrown: a retry would run it again.
 */
final class ScenarioExecutor
{
  /** Runs kept for each scenario, the newest. */
  public const HISTORY = 20;
  /** The worker runs nothing else meanwhile, planned captures included: the steps left after this are not run. */
  public const MAX_SECONDS = 1800;

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly ScenarioRunRepository $runs,
    private readonly WebJourneyRunRepository $journeyRuns,
    private readonly JourneyTester $tester,
    private readonly SnapshotBuilder $snapshotBuilder,
    private readonly ClockInterface $clock,
    private readonly LoggerInterface $logger,
    private readonly TranslatorInterface $translator,
  ) {
  }

  /** Runs a queued run to its end; it is finished, whatever happens, when this returns. */
  public function execute(ScenarioRun $run): void
  {
    $run->start($this->clock->now());
    $this->entityManager->flush();
    // Only in memory, for the length of the run: never stored nor sent to the AI.
    $session = $run->isSharedSession() ? [] : null;
    // Like the session: the values handed on, by variable, for the length of the run.
    $handed = [];
    $stopped = false;
    $failed = false;
    $error = null;
    $deadline = $this->clock->now()->getTimestamp() + self::MAX_SECONDS;

    try {
      foreach ($run->getScenario()->getSteps() as $step) {
        $started = $this->clock->now();
        if (!$stopped && $started->getTimestamp() >= $deadline) {
          $stopped = true;
          $failed = true;
          $error = 'scenario.error.too_long';
        }
        $result = match (true) {
          $stopped => ['status' => ScenarioRun::STEP_SKIPPED],
          $step->isJourney() => $this->testJourney($run, $step, $session, $handed),
          default => $this->capture($run, $step, $session, $handed),
        };
        $run->addStep($result + [
          'position' => $step->getPosition(),
          'kind' => $step->getKind(),
          'label' => $step->getLabel(),
          'message' => null,
          'journey_id' => $step->getJourney()?->getId(),
          'journey_run_id' => null,
          'snapshot_id' => null,
          'status_code' => null,
          // Their names only.
          'values' => [],
          'duration' => $stopped ? null : max(0, $this->clock->now()->getTimestamp() - $started->getTimestamp()),
        ]);
        $this->entityManager->flush();
        if (in_array($result['status'], [ScenarioRun::STATUS_FAILED, ScenarioRun::STATUS_ERROR], true)) {
          $failed = true;
          $stopped = $run->getOnFailure() === Scenario::ON_FAILURE_STOP;
        }
      }
      $this->finish($run, $failed ? ScenarioRun::STATUS_FAILED : ScenarioRun::STATUS_PASSED, $error);
    } catch (\Throwable $exception) {
      $this->logger->error('Scenario run {id} failed: {message}', ['id' => $run->getId(), 'message' => $exception->getMessage(), 'exception' => $exception]);
      if (!$this->entityManager->isOpen()) {
        throw $exception;
      }
      $this->finish($run, ScenarioRun::STATUS_ERROR, 'scenario.error.unexpected');
    }
  }

  /** Ends the run with this outcome, then drops the oldest runs of its scenario. */
  public function finish(ScenarioRun $run, string $status, ?string $error): void
  {
    $run->finish($status, $error, $this->clock->now());
    $this->entityManager->flush();
    $this->runs->prune($run->getScenario(), self::HISTORY);
  }

  /**
   * @param array<string, mixed>|null $session
   * @param array<string, string>     $handed  the values handed on so far, with this step's once it ends
   *
   * @return array{status: string, message?: ?string, journey_run_id?: int, values?: list<string>}
   */
  private function testJourney(ScenarioRun $run, ScenarioStep $step, ?array &$session, array &$handed): array
  {
    $journey = $step->getJourney();
    if ($journey === null) {
      return ['status' => ScenarioRun::STATUS_ERROR, 'message' => 'scenario.error.journey_deleted'];
    }
    // A test started by hand or by another scenario: two browsers would act on the site twice.
    if ($this->journeyRuns->hasActive($journey, $this->clock->now()->modify(JourneyLauncher::STALE_AFTER))) {
      return ['status' => ScenarioRun::STATUS_ERROR, 'message' => 'scenario.error.journey_busy'];
    }

    $test = new WebJourneyRun($journey, $run->getStartedBy(), $this->clock->now(), $run->getLocale())
      ->setScenarioRun($run)
      ->setSchedule($run->getSchedule());
    $this->entityManager->persist($test);
    $this->entityManager->flush();
    $extractions = $step->getName() === null ? [] : $step->getExtractions();
    $read = [];
    $this->tester->test($test, $session, $handed, $extractions, $read);
    $result = [
      'status' => match ($test->getStatus()) {
        WebJourneyRun::STATUS_PASSED => ScenarioRun::STATUS_PASSED,
        WebJourneyRun::STATUS_FAILED => ScenarioRun::STATUS_FAILED,
        default => ScenarioRun::STATUS_ERROR,
      },
      'message' => JourneyTester::reason($test),
      'journey_run_id' => (int) $test->getId(),
    ];
    if ($step->getName() === null || $result['status'] !== ScenarioRun::STATUS_PASSED) {
      return $result;
    }

    return $this->hand($run, $result, $handed, StepExtractions::fromJourney($step->getName(), $extractions, $read ?? []));
  }

  /**
   * A capture fails without an answer or with an error status (400 and above): the scenario expected the page.
   *
   * @param array<string, mixed>|null $session
   * @param array<string, string>     $handed  the values handed on so far, with this step's once it ends
   *
   * @return array{status: string, message?: ?string, snapshot_id?: int, status_code?: ?int, values?: list<string>}
   */
  private function capture(ScenarioRun $run, ScenarioStep $step, ?array $session, array &$handed): array
  {
    $source = $step->getSource();
    if ($source === null) {
      return ['status' => ScenarioRun::STATUS_ERROR, 'message' => 'scenario.error.source_deleted'];
    }
    try {
      $snapshot = $this->snapshotBuilder->buildSnapshot($source, SessionCookies::header($session, (string) $source->getUrl(), $this->clock->now()), null, $handed);
    } catch (UserMessageException|UserRuntimeException $exception) {
      // Translated now: the parameters of the message are not kept.
      return ['status' => ScenarioRun::STATUS_ERROR, 'message' => $exception->trans($this->translator, $run->getLocale())];
    }
    if ($snapshot === null) {
      return ['status' => ScenarioRun::STATUS_FAILED, 'message' => 'scenario.error.capture_failed'];
    }
    $this->entityManager->persist($snapshot->setOwner($run->getStartedBy()));
    $this->entityManager->flush();
    $code = $snapshot->getStatusCode();
    $result = [
      'status' => $code !== null && $code >= 400 ? ScenarioRun::STATUS_FAILED : ScenarioRun::STATUS_PASSED,
      'snapshot_id' => (int) $snapshot->getId(),
      'status_code' => $code,
    ];
    if ($step->getName() === null || $result['status'] !== ScenarioRun::STATUS_PASSED) {
      return $result;
    }

    return $this->hand($run, $result, $handed, StepExtractions::fromCapture($step->getName(), $step->getExtractions(), $snapshot));
  }

  /**
   * Adds a step's values to those handed on; a value not found fails the step, the next ones expect it.
   *
   * @template T of array{status: string, message?: ?string}
   *
   * @param T                                          $result
   * @param array<string, string>                      $handed
   * @param array{array<string, string>, list<string>} $found  the values, and the variables not found
   *
   * @return T&array{values: list<string>}
   */
  private function hand(ScenarioRun $run, array $result, array &$handed, array $found): array
  {
    [$values, $missing] = $found;
    $handed = $values + $handed;
    $result['values'] = array_keys($values);
    if ($missing !== []) {
      $result['status'] = ScenarioRun::STATUS_FAILED;
      // Translated now: the parameters of the message are not kept.
      $result['message'] = $this->translator->trans('scenario.error.value_missing', ['variables' => implode(', ', $missing), 'count' => count($missing)], 'messages', $run->getLocale());
    }

    return $result;
  }
}
