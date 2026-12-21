<?php

declare(strict_types=1);

namespace App\Journey;

use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use App\Translation\UserMessageException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Turns a passed test of a journey in plain language into JavaScript for the runner's `page` object:
 * the actions the AI took, in order, on the stable selector the runner recorded for each element
 * (never the numbers of the page), with what it typed or chose, {{variables}} included, so that the
 * journey replays without calling the AI. Failed steps, which the AI then worked around, are left out;
 * its reasons stay as comments. The code runs in the same sandbox as any journey in JavaScript.
 */
final class JourneyScriptConverter
{
  /** Actions written as code, with the arguments they need. */
  private const ON_ELEMENT = ['click', 'fill', 'select', 'check'];

  public function __construct(private readonly TranslatorInterface $translator)
  {
  }

  /** Whether this test can be converted: a passed test of a description in plain language. */
  public static function convertible(WebJourneyRun $run): bool
  {
    return $run->getMode() === WebJourney::MODE_AI && $run->getStatus() === WebJourneyRun::STATUS_PASSED;
  }

  /**
   * @throws UserMessageException when the test cannot be converted, or a step lacks what its code needs
   */
  public function convert(WebJourneyRun $run, string $locale): string
  {
    if (!self::convertible($run)) {
      throw new UserMessageException('journey.convert.error.not_convertible');
    }
    $lines = [
      '// '.self::comment($this->translator->trans('journey.convert.header', [
        'id' => (int) $run->getId(),
        'date' => ($run->getStartedAt() ?? $run->getQueuedAt())->format('Y-m-d H:i'),
      ], 'messages', $locale)),
    ];
    $count = 0;
    foreach ($run->getSteps() as $position => $step) {
      $code = self::code($step, $position === 0);
      if ($code === null) {
        continue;
      }
      $lines[] = '';
      if (($step['note'] ?? null) !== null) {
        $lines[] = '// '.self::comment($step['note']);
      }
      $lines[] = $code;
      ++$count;
    }
    $verdict = array_last($run->getSteps());
    if (($verdict['action'] ?? null) === 'done' && ($verdict['note'] ?? null) !== null) {
      $lines[] = '';
      $lines[] = '// '.self::comment($this->translator->trans('journey.convert.verdict', ['note' => $verdict['note']], 'messages', $locale));
    }
    if ($count === 0) {
      throw new UserMessageException('journey.convert.error.no_action');
    }
    $script = implode("\n", $lines)."\n";
    if (mb_strlen($script) > WebJourney::MAX_SCRIPT_LENGTH) {
      throw new UserMessageException('journey.convert.error.too_long');
    }

    return $script;
  }

  /**
   * The line of code of a step, or null for one left out: failed, the first visit, the verdict.
   *
   * @param array<string, mixed> $step
   *
   * @throws UserMessageException when an action on an element has no selector (a test older than the conversion)
   */
  private static function code(array $step, bool $first): ?string
  {
    $action = (string) ($step['action'] ?? '');
    if (($step['passed'] ?? false) !== true || ($first && $action === 'goto')) {
      return null;
    }
    $selector = $step['selector'] ?? null;
    $input = $step['input'] ?? null;
    if ((in_array($action, self::ON_ELEMENT, true) || ($action === 'press' && ($step['target'] ?? null) !== 'body')) && $selector === null) {
      throw new UserMessageException('journey.convert.error.no_selector', ['index' => (int) ($step['index'] ?? 0)]);
    }

    return match ($action) {
      'click', 'check' => sprintf('page.%s(%s);', $action, self::literal($selector)),
      'fill', 'select' => sprintf('page.%s(%s, %s);', $action, self::literal($selector), self::literal((string) $input)),
      'press' => sprintf('page.press(%s, %s);', self::literal($selector ?? 'body'), self::literal((string) ($input ?? 'Enter'))),
      'goto' => $input === null ? null : sprintf('page.goto(%s);', self::literal($input)),
      'scroll' => sprintf('page.scroll(%s);', self::literal($input === 'up' ? 'up' : 'down')),
      'back' => 'page.back();',
      'wait' => sprintf('page.wait(%d);', max(0, min(10000, (int) ($input ?? 1500)))),
      default => null,
    };
  }

  /** A JavaScript string literal: JSON's, with the line separators escaped. */
  private static function literal(string $value): string
  {
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  }

  /** One line of comment, whatever the AI wrote. */
  private static function comment(string $text): string
  {
    return trim(preg_replace('/[\r\n\x{2028}\x{2029}]+/u', ' ', $text) ?? '');
  }
}
