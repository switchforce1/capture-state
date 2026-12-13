<?php

declare(strict_types=1);

namespace App\Check;

use App\Ai\AiContentVerifier;
use App\Ai\ScheduleConnectorResolver;
use App\Entity\CaptureSchedule;
use App\Entity\Snapshot;
use App\Translation\UserMessageException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Runs the verifications of a schedule on each new capture. An AI rule that
 * cannot be answered (connector, quota, size) counts as failed, with the reason.
 */
final class ScheduleChecker
{
  public function __construct(
    private readonly ContentChecker $checker,
    private readonly AiContentVerifier $verifier,
    private readonly ScheduleConnectorResolver $connectors,
    private readonly TranslatorInterface $translator,
  ) {
  }

  /**
   * @param iterable<Snapshot> $snapshots
   *
   * @return list<array{source: string, rule: array<string, ?string>, passed: bool, actual: ?string, reason: ?string}>
   */
  public function check(CaptureSchedule $schedule, iterable $snapshots): array
  {
    $rules = $schedule->getChecks();
    if ($rules === []) {
      return [];
    }
    $aiRules = array_filter($rules, static fn (array $rule): bool => $rule['kind'] === CheckRule::KIND_AI);
    $connector = null;
    $connectorError = null;
    if ($aiRules !== []) {
      try {
        $connector = $this->connectors->resolve($schedule);
      } catch (UserMessageException $exception) {
        $connectorError = $exception->trans($this->translator);
      }
    }

    $results = [];
    foreach ($snapshots as $snapshot) {
      $source = (string) $snapshot->getSource()?->getLabel();
      $data = $snapshot->getData();
      $answers = $aiRules === [] ? [] : $this->askAi($schedule, $connector, $connectorError, $aiRules, $data);
      foreach ($rules as $index => $rule) {
        $outcome = $rule['kind'] === CheckRule::KIND_AI
          ? $answers[$index]
          : $this->checker->check($rule, $data) + ['reason' => null];
        $results[] = ['source' => $source, 'rule' => $rule] + $outcome + ['actual' => null, 'reason' => null];
      }
    }

    return $results;
  }

  /**
   * @param array<int, array<string, ?string>> $aiRules indexed like the schedule's rules
   * @param array{provider: \App\Ai\AiProvider, model: string, key: string}|null $connector
   *
   * @return array<int, array{passed: bool, reason: ?string}>
   */
  private function askAi(CaptureSchedule $schedule, ?array $connector, ?string $error, array $aiRules, mixed $data): array
  {
    if ($connector !== null) {
      try {
        $answers = $this->verifier->verify(
          $connector['provider'],
          $connector['model'],
          $connector['key'],
          array_values(array_map(static fn (array $rule): string => (string) $rule['value'], $aiRules)),
          $data,
          $schedule->getAiLocale(),
        );

        return array_combine(array_keys($aiRules), $answers);
      } catch (UserMessageException $exception) {
        $error = $exception->trans($this->translator);
      } catch (\JsonException) {
        $error = $this->translator->trans('error.comparison_unreadable');
      }
    }

    return array_map(static fn (): array => ['passed' => false, 'reason' => $error], $aiRules);
  }
}
