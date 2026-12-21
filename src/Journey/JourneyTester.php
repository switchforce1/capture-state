<?php

declare(strict_types=1);

namespace App\Journey;

use App\Ai\AiUsage;
use App\Ai\AiProvider;
use App\Ai\ConnectorVault;
use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use App\Journey\Visual\VisualCheck;
use App\Repository\AiConnectorRepository;
use App\Repository\WebJourneyRunRepository;
use App\Repository\WebJourneyScreenshotRepository;
use App\Translation\UserMessageException;
use App\Translation\UserRuntimeException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Runs one test of a web journey and records each step as it comes, so that
 * the journey's page shows it live. A failure is recorded on the run rather
 * than thrown: a retry would run the journey again. Used by RunWebJourneyHandler
 * for the tests started by hand and by RunCaptureScheduleHandler for the planned ones.
 */
final class JourneyTester
{
  /** Tests kept for each journey, the newest. */
  public const HISTORY = 10;

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly WebJourneyRunRepository $runs,
    private readonly WebJourneyScreenshotRepository $screenshots,
    private readonly JourneyRunner $runner,
    private readonly JourneyAgent $agent,
    private readonly AiConnectorRepository $connectors,
    private readonly ConnectorVault $vault,
    private readonly ClockInterface $clock,
    private readonly LoggerInterface $logger,
    private readonly TranslatorInterface $translator,
    private readonly ?VisualCheck $visual = null,
    private readonly ?AiUsage $usage = null,
  ) {
  }

  /**
   * Runs a queued test to its end; it is finished, whatever happens, when this returns.
   *
   * @param array<string, mixed>|null $session in a scenario with a shared session, the browser session the test starts
   *                                           with, replaced by the one it ends with; see JourneyRunner::run()
   * @param array<string, string> $handed      in a scenario, the values the previous steps handed on, by variable
   * @param list<array{name: string, from: string, path: ?string}> $extractions in a scenario, what to read on the
   *                                           last page
   * @param array<string, string>|null $values set to the values read, by name, when the runner ended; never stored
   */
  public function test(WebJourneyRun $run, ?array &$session = null, array $handed = [], array $extractions = [], ?array &$values = null): void
  {
    $values = [];
    $journey = $run->getJourney();
    $run->start($this->clock->now());
    $this->entityManager->flush();

    try {
      $decide = null;
      $verdict = null;
      if (!$journey->isAi() && $journey->isSelfHeal()) {
        $decide = $this->repairer($run, $journey);
      }
      if ($journey->isAi()) {
        $connector = $this->connector($journey);
        $decide = function (array $page) use ($run, $journey, $connector, $handed, &$verdict): array {
          $taken = count($run->getSteps()) - 1;
          if ($taken >= JourneyRunner::MAX_AGENT_STEPS) {
            $verdict = [WebJourneyRun::STATUS_FAILED, 'journey.error.too_many_steps', null];

            return ['action' => 'end'];
          }
          try {
            $action = $this->counted($run, $journey, fn (): array => $this->agent->next(
              $connector['provider'],
              $connector['model'],
              $connector['key'],
              (string) $journey->getScript(),
              $page,
              $run->getSteps(),
              JourneyRunner::MAX_AGENT_STEPS - $taken,
              $run->getLocale(),
              // Names only: the runner substitutes the values, secrets included.
              array_merge(array_keys($handed), array_keys($journey->getSource()?->getSourceGroup()?->getDefaultEnvironment()?->values() ?? [])),
            ));
          } catch (InvalidAgentAnswer) {
            $verdict = [WebJourneyRun::STATUS_ERROR, 'journey.error.ai_invalid_answer', null];

            return ['action' => 'end'];
          } catch (UserMessageException|UserRuntimeException $exception) {
            $verdict = [WebJourneyRun::STATUS_ERROR, $exception->trans($this->translator, $run->getLocale()), null];

            return ['action' => 'end'];
          }
          if ($action['action'] === 'done') {
            $verdict = [$action['passed'] ? WebJourneyRun::STATUS_PASSED : WebJourneyRun::STATUS_FAILED, null, $action['note']];

            return ['action' => 'end'];
          }

          return $action;
        };
      }

      $result = $this->runner->run(
        $journey,
        fn (array $step) => $this->record($run, $step),
        $decide,
        $session,
        fn (): bool => $this->runs->isStopRequested((int) $run->getId()),
        $handed,
        $extractions,
      );
      $values = $result['values'] ?? [];
      if ($session !== null) {
        $session = $result['session'] ?? $session;
      }
      if ($result['status'] === 'stopped') {
        // Asked by a user, see WebJourneyCrudController::stopRun(): the AI's verdict, if any, no longer counts.
        $this->finish($run, WebJourneyRun::STATUS_STOPPED, 'journey.error.stopped');

        return;
      }

      if ($verdict !== null) {
        [$status, $error, $note] = $verdict;
        // The AI's conclusion, as the last step.
        $this->record($run, [
          'index' => count($run->getSteps()) + 1,
          'action' => 'done',
          'note' => $note,
          'passed' => $status === WebJourneyRun::STATUS_PASSED,
          'error' => $error,
        ]);
        if ($result['status'] === 'error') {
          [$status, $error] = [WebJourneyRun::STATUS_ERROR, $result['error']];
        }
      } elseif ($journey->isAi() && $result['status'] === 'passed') {
        // The browser stopped before the AI concluded.
        [$status, $error] = [WebJourneyRun::STATUS_ERROR, $result['error'] ?? 'journey.error.no_verdict'];
      } else {
        $status = match ($result['status']) {
          'passed' => WebJourneyRun::STATUS_PASSED,
          'failed' => WebJourneyRun::STATUS_FAILED,
          default => WebJourneyRun::STATUS_ERROR,
        };
        $error = $result['error'];
      }
      if ($status === WebJourneyRun::STATUS_PASSED || $status === WebJourneyRun::STATUS_FAILED) {
        // A passed test may fail on its screenshots, when its journey asks so.
        if ($this->compareScreenshots($run) && $status === WebJourneyRun::STATUS_PASSED) {
          [$status, $error] = [WebJourneyRun::STATUS_FAILED, 'journey.error.visual_regression'];
        }
      }
      $this->finish($run, $status, $error);
    } catch (UserMessageException|UserRuntimeException $exception) {
      // Translated now: the parameters of the message are not kept.
      $this->finish($run, WebJourneyRun::STATUS_ERROR, $exception->trans($this->translator, $run->getLocale()));
    } catch (\Throwable $exception) {
      $this->logger->error('Web journey run {id} failed: {message}', ['id' => $run->getId(), 'message' => $exception->getMessage(), 'exception' => $exception]);
      $this->finish($run, WebJourneyRun::STATUS_ERROR, 'journey.error.unexpected');
    }
  }

  /** See VisualCheck; a comparison that fails never fails the test. */
  private function compareScreenshots(WebJourneyRun $run): bool
  {
    try {
      return $this->visual?->check($run) ?? false;
    } catch (\Throwable $exception) {
      $run->setVisual(null);
      $this->logger->error('Visual check of web journey run {id} failed: {message}', ['id' => $run->getId(), 'message' => $exception->getMessage(), 'exception' => $exception]);

      return false;
    }
  }

  /** @param array<string, mixed> $step an event of the runner */
  private function record(WebJourneyRun $run, array $step): void
  {
    $index = is_int($step['index'] ?? null) ? $step['index'] : count($run->getSteps()) + 1;
    $screenshot = is_string($step['screenshot'] ?? null) ? base64_decode($step['screenshot'], true) : false;
    $kept = is_string($screenshot) && $this->screenshots->save((int) $run->getId(), $index, $screenshot);
    $text = static fn (mixed $value, int $max): ?string => is_scalar($value) && (string) $value !== '' ? mb_substr((string) $value, 0, $max) : null;
    $run->addStep([
      'index' => $index,
      'action' => $text($step['action'] ?? null, 20) ?? 'error',
      'target' => $text($step['target'] ?? null, 200),
      'value' => $text($step['value'] ?? null, 120),
      'note' => $text($step['note'] ?? null, 300),
      'passed' => ($step['passed'] ?? false) === true,
      'error' => JourneyRunner::error($text($step['error'] ?? null, 500)),
      'url' => $text($step['url'] ?? null, 500),
      'title' => $text($step['title'] ?? null, 200),
      'screenshot' => $kept,
      // How to find the element again, and what the AI typed: see JourneyScriptConverter.
      'selector' => $text($step['selector'] ?? null, 500),
      'input' => $text($step['input'] ?? null, 1000),
      // The selector the script gave, when the AI chose another element.
      'healed' => $text($step['healed'] ?? null, 200),
    ]);
    $this->entityManager->flush();
  }

  /**
   * In JavaScript with self-repair: asks the AI for the element to use in place of the one an action did not
   * find. A connector that is missing or fails leaves the step failed, as without repair.
   *
   * @return callable(array<string, mixed>): array<string, mixed>
   */
  private function repairer(WebJourneyRun $run, WebJourney $journey): callable
  {
    return function (array $page) use ($run, $journey): array {
      if (!is_array($page['heal'] ?? null)) {
        return ['action' => 'end'];
      }
      try {
        $connector = $this->connector($journey);

        return $this->counted($run, $journey, fn (): array => $this->agent->repair(
          $connector['provider'],
          $connector['model'],
          $connector['key'],
          (string) ($journey->getGoal() ?? $journey->getName()),
          $page['heal'],
          $page,
          $run->getLocale(),
        ));
      } catch (\Throwable $exception) {
        $this->logger->warning('Repair of web journey run {id} failed: {message}', ['id' => $run->getId(), 'message' => $exception->getMessage()]);

        return ['action' => 'end'];
      }
    };
  }

  /**
   * An AI call of the test, counted for the journey's owner and connector, and for the schedule that runs it,
   * directly or through a scenario: its ceiling may refuse the call, see AiUsage.
   *
   * @template T
   *
   * @param callable(): T $call
   *
   * @return T
   */
  private function counted(WebJourneyRun $run, WebJourney $journey, callable $call): mixed
  {
    $owner = $journey->getOwner();
    if ($this->usage === null || $owner === null) {
      return $call();
    }

    return $this->usage->within((int) $owner->getId(), $journey->getAiConnectorId(), AiUsage::FEATURE_JOURNEY, $run->getSchedule() ?? $run->getScenarioRun()?->getSchedule(), $call);
  }

  /** @return array{provider: AiProvider, model: string, key: string} */
  private function connector(WebJourney $journey): array
  {
    $owner = $journey->getOwner();
    $id = $journey->getAiConnectorId();
    $item = $owner === null || $id === null ? null : $this->connectors->activeKey($owner, $id);
    if ($item === null) {
      throw new UserMessageException('journey.error.connector_unavailable');
    }

    return [
      'provider' => AiProvider::from($item['provider']),
      'model' => $item['model'],
      'key' => $this->vault->open($item['sealed_key']),
    ];
  }

  /**
   * Why a finished test did not pass: its error or, after a failed step, that step's error or note.
   * A translation key (see admin/journey/_error.html.twig) or the text of the journey; null for a passed test.
   */
  public static function reason(WebJourneyRun $run): ?string
  {
    if ($run->getStatus() === WebJourneyRun::STATUS_PASSED) {
      return null;
    }
    if ($run->getError() !== null) {
      return $run->getError();
    }
    foreach (array_reverse($run->getSteps()) as $step) {
      if (!$step['passed'] && ($step['error'] ?? $step['note'] ?? null) !== null) {
        return $step['error'] ?? $step['note'];
      }
    }

    return null;
  }

  /** Ends the run with this outcome, then drops the oldest tests of its journey. */
  public function finish(WebJourneyRun $run, string $status, ?string $error): void
  {
    $run->finish($status, $error, $this->clock->now());
    $this->entityManager->flush();
    $this->runs->prune($run->getJourney(), self::HISTORY);
  }
}
