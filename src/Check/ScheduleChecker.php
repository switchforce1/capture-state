<?php

declare(strict_types=1);

namespace App\Check;

use App\Ai\AiUsage;
use App\Ai\AiContentVerifier;
use App\Ai\ScheduleConnectorResolver;
use App\Entity\CaptureSchedule;
use App\Entity\Snapshot;
use App\Environment\EnvironmentResolver;
use App\Translation\UserMessageException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Runs the verifications of a schedule on each new capture: path rules on its
 * content, HTTP status or headers, JSON Schema rules, JavaScript rules in the sandbox, and AI rules
 * on the connector chosen for each rule. An AI rule that cannot be answered
 * (connector, quota, size) or a JavaScript rule that cannot run counts as
 * failed, with the reason. The results are kept on each capture and returned
 * for the run.
 */
final class ScheduleChecker
{
  public function __construct(
    private readonly ContentChecker $checker,
    private readonly JavaScriptSandbox $sandbox,
    private readonly AiContentVerifier $verifier,
    private readonly ScheduleConnectorResolver $connectors,
    private readonly TranslatorInterface $translator,
    private readonly ?AiUsage $usage = null,
  ) {
  }

  /**
   * @param iterable<Snapshot> $snapshots
   *
   * @return list<array{source: string, rule: array<string, mixed>, passed: bool, actual: ?string, reason: ?string}>
   */
  public function check(CaptureSchedule $schedule, iterable $snapshots): array
  {
    $rules = $schedule->getChecks();
    if ($rules === []) {
      return [];
    }
    $jsRules = array_filter($rules, static fn (array $rule): bool => $rule['kind'] === CheckRule::KIND_JS);
    $aiRules = array_filter($rules, static fn (array $rule): bool => $rule['kind'] === CheckRule::KIND_AI);
    $connectors = $this->connectors($schedule, $aiRules);

    $results = [];
    foreach ($snapshots as $snapshot) {
      $source = (string) $snapshot->getSource()?->getLabel();
      $capture = CheckedCapture::fromSnapshot($snapshot);
      $answers = $this->runJavaScript($schedule, $jsRules, $capture) + $this->askAi($schedule, $connectors, $aiRules, $capture);
      $own = [];
      foreach ($rules as $index => $rule) {
        $outcome = $answers[$index] ?? $this->checker->checkCapture($rule, $capture) + ['reason' => null];
        if (is_string($outcome['reason']) && str_starts_with($outcome['reason'], 'error.check_schema_')) {
          $outcome['reason'] = $this->translator->trans($outcome['reason'], [], null, $schedule->getAiLocale());
        }
        $own[] = ['source' => $source, 'rule' => $rule] + $outcome + ['actual' => null, 'reason' => null];
      }
      $snapshot->setCheckResults(array_map(static fn (array $result): array => array_diff_key($result, ['source' => true]), $own));
      array_push($results, ...$own);
    }

    return $results;
  }

  /**
   * Opens each connector the AI rules use once: the rule's own, or the schedule's.
   *
   * @param array<int, array<string, mixed>> $aiRules
   *
   * @return array<string, array{provider: \App\Ai\AiProvider, model: string, key: string}|string> by connector id, or the reason it is unavailable
   */
  private function connectors(CaptureSchedule $schedule, array $aiRules): array
  {
    $connectors = [];
    foreach ($aiRules as $rule) {
      $id = $rule['connector'] ?? null;
      $key = (string) ($id ?? 'schedule');
      if (array_key_exists($key, $connectors)) {
        continue;
      }
      try {
        $connectors[$key] = $this->connectors->resolve($schedule, $id);
      } catch (UserMessageException $exception) {
        $connectors[$key] = $exception->trans($this->translator);
      }
    }

    return $connectors;
  }

  /**
   * @param array<int, array<string, mixed>> $jsRules indexed like the schedule's rules
   *
   * @return array<int, array{passed: bool, reason: ?string}>
   */
  private function runJavaScript(CaptureSchedule $schedule, array $jsRules, CheckedCapture $capture): array
  {
    if ($jsRules === []) {
      return [];
    }
    $results = $this->sandbox->run(array_values(array_map(static fn (array $rule): string => (string) $rule['value'], $jsRules)), $capture);

    return array_combine(array_keys($jsRules), array_map(fn (array $result): array => [
      'passed' => $result['passed'],
      'reason' => $result['reason'] !== null && str_starts_with($result['reason'], 'error.check_js_')
        ? $this->translator->trans($result['reason'], [], null, $schedule->getAiLocale())
        : $result['reason'],
    ], $results));
  }

  /**
   * One request per connector, with all the rules that use it.
   *
   * @param array<string, array{provider: \App\Ai\AiProvider, model: string, key: string}|string> $connectors
   * @param array<int, array<string, mixed>> $aiRules indexed like the schedule's rules
   *
   * @return array<int, array{passed: bool, reason: ?string}>
   */
  private function askAi(CaptureSchedule $schedule, array $connectors, array $aiRules, CheckedCapture $capture): array
  {
    $answers = [];
    $groups = [];
    foreach ($aiRules as $index => $rule) {
      $groups[(string) ($rule['connector'] ?? 'schedule')][$index] = $rule;
    }
    foreach ($groups as $key => $group) {
      $connector = $connectors[$key];
      $error = is_string($connector) ? $connector : null;
      if (is_array($connector)) {
        try {
          $verify = fn (): array => $this->verifier->verify(
            $connector['provider'],
            $connector['model'],
            $connector['key'],
            array_values(array_map(static fn (array $rule): string => (string) $rule['value'], $group)),
            // A page may echo a secret of its environment: the AI gets {{name}} instead.
            json_decode(EnvironmentResolver::mask(
              json_encode($capture->forAi(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
              $schedule->getEnvironment() ?? $schedule->getTargetGroup()?->getDefaultEnvironment(),
              $schedule->getComparedEnvironment(),
            ), true, 512, JSON_THROW_ON_ERROR),
            $schedule->getAiLocale(),
          );
          // Counted for the owner and the schedule, whose ceiling may refuse it, see AiUsage.
          $verdicts = $this->usage === null || $schedule->getOwner() === null
            ? $verify()
            : $this->usage->within((int) $schedule->getOwner()->getId(), $connector['id'] ?? null, AiUsage::FEATURE_CHECK, $schedule, $verify);
          $answers += array_combine(array_keys($group), $verdicts);
          continue;
        } catch (UserMessageException $exception) {
          $error = $exception->trans($this->translator);
        } catch (\JsonException) {
          $error = $this->translator->trans('error.comparison_unreadable');
        }
      }
      $answers += array_map(static fn (): array => ['passed' => false, 'reason' => $error], $group);
    }

    return $answers;
  }
}
