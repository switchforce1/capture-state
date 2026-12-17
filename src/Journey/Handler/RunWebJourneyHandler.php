<?php

declare(strict_types=1);

namespace App\Journey\Handler;

use App\Ai\AiProvider;
use App\Ai\ConnectorVault;
use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use App\Journey\InvalidAgentAnswer;
use App\Journey\JourneyAgent;
use App\Journey\JourneyRunner;
use App\Journey\Message\RunWebJourney;
use App\Repository\AiConnectorRepository;
use App\Repository\WebJourneyRunRepository;
use App\Repository\WebJourneyScreenshotRepository;
use App\Translation\UserMessageException;
use App\Translation\UserRuntimeException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Runs one test of a web journey and records each step as it comes, so that
 * the journey's page shows it live. A failure is recorded on the run rather
 * than thrown: a retry would run the journey again.
 */
#[AsMessageHandler]
final class RunWebJourneyHandler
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
  ) {
  }

  public function __invoke(RunWebJourney $message): void
  {
    $run = $this->runs->find($message->runId);
    if (!$run instanceof WebJourneyRun) {
      return;
    }
    if ($run->getStatus() !== WebJourneyRun::STATUS_QUEUED) {
      // Delivered again: the worker stopped during this test. Running it again would act on the site twice.
      if ($run->getStatus() === WebJourneyRun::STATUS_RUNNING) {
        $this->finish($run, WebJourneyRun::STATUS_ERROR, 'journey.error.interrupted');
      }

      return;
    }
    $journey = $run->getJourney();
    $run->start($this->clock->now());
    $this->entityManager->flush();

    try {
      $decide = null;
      $verdict = null;
      if ($journey->isAi()) {
        $connector = $this->connector($journey);
        $decide = function (array $page) use ($run, $journey, $connector, &$verdict): array {
          $taken = count($run->getSteps()) - 1;
          if ($taken >= JourneyRunner::MAX_AGENT_STEPS) {
            $verdict = [WebJourneyRun::STATUS_FAILED, 'journey.error.too_many_steps', null];

            return ['action' => 'end'];
          }
          try {
            $action = $this->agent->next(
              $connector['provider'],
              $connector['model'],
              $connector['key'],
              (string) $journey->getScript(),
              $page,
              $run->getSteps(),
              JourneyRunner::MAX_AGENT_STEPS - $taken,
              $run->getLocale(),
            );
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

      $result = $this->runner->run($journey, fn (array $step) => $this->record($run, $step), $decide);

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
      $this->finish($run, $status, $error);
    } catch (UserMessageException|UserRuntimeException $exception) {
      // Translated now: the parameters of the message are not kept.
      $this->finish($run, WebJourneyRun::STATUS_ERROR, $exception->trans($this->translator, $run->getLocale()));
    } catch (\Throwable $exception) {
      $this->logger->error('Web journey run {id} failed: {message}', ['id' => $message->runId, 'message' => $exception->getMessage(), 'exception' => $exception]);
      $this->finish($run, WebJourneyRun::STATUS_ERROR, 'journey.error.unexpected');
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
    ]);
    $this->entityManager->flush();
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

  private function finish(WebJourneyRun $run, string $status, ?string $error): void
  {
    $run->finish($status, $error, $this->clock->now());
    $this->entityManager->flush();
    $this->runs->prune($run->getJourney(), self::HISTORY);
  }
}
