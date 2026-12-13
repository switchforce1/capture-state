<?php

declare(strict_types=1);

namespace App\Check;

/**
 * A verification run on each capture of a schedule. Stored as an array in
 * CaptureSchedule::$checks: ['kind' => 'path'|'ai', 'path' => ?, 'operator' => ?, 'value' => ?].
 *
 * A path names a value in the captured data: keys separated by dots, with [n]
 * for a list item (from 0 in JSON) or for the n-th element of that name in
 * HTML and XML (from 1), for example "data.items[0].status" or "html.body[1].h1[1].#text".
 */
final class CheckRule
{
  public const KIND_PATH = 'path';
  public const KIND_AI = 'ai';

  public const OPERATORS = ['exists', 'missing', 'equals', 'not_equals', 'contains', 'not_contains', 'matches', 'gte', 'lte'];
  /** Operators that compare with nothing. */
  public const UNARY = ['exists', 'missing'];
  public const NUMERIC = ['gte', 'lte'];

  public const MAX_RULES = 20;
  public const MAX_LENGTH = 500;

  /**
   * Cleans a rule from the form: trimmed strings, and only what its kind uses.
   *
   * @param array<string, mixed> $rule
   *
   * @return array{kind: string, path: ?string, operator: ?string, value: ?string}
   */
  public static function normalize(array $rule): array
  {
    $text = static fn (string $name): ?string => isset($rule[$name]) && is_scalar($rule[$name]) && trim((string) $rule[$name]) !== ''
      ? trim((string) $rule[$name])
      : null;
    $kind = $text('kind') === self::KIND_AI ? self::KIND_AI : self::KIND_PATH;
    if ($kind === self::KIND_AI) {
      return ['kind' => $kind, 'path' => null, 'operator' => null, 'value' => $text('value')];
    }
    $operator = $text('operator');

    return [
      'kind' => $kind,
      'path' => $text('path'),
      'operator' => $operator,
      'value' => in_array($operator, self::UNARY, true) ? null : $text('value'),
    ];
  }

  /**
   * The translation key of the first problem of a rule, or null when it can run.
   *
   * @param array{kind: string, path: ?string, operator: ?string, value: ?string} $rule
   */
  public static function problem(array $rule): ?string
  {
    if ($rule['kind'] === self::KIND_AI) {
      return match (true) {
        $rule['value'] === null => 'error.check_ai_rule_required',
        mb_strlen($rule['value']) > self::MAX_LENGTH => 'error.check_too_long',
        default => null,
      };
    }

    return match (true) {
      $rule['path'] === null => 'error.check_path_required',
      mb_strlen($rule['path']) > self::MAX_LENGTH => 'error.check_too_long',
      !in_array($rule['operator'], self::OPERATORS, true) => 'error.check_operator_required',
      in_array($rule['operator'], self::UNARY, true) => null,
      $rule['value'] === null => 'error.check_value_required',
      mb_strlen($rule['value']) > self::MAX_LENGTH => 'error.check_too_long',
      in_array($rule['operator'], self::NUMERIC, true) && !is_numeric($rule['value']) => 'error.check_number_required',
      $rule['operator'] === 'matches' && @preg_match(self::pattern($rule['value']), '') === false => 'error.check_invalid_pattern',
      default => null,
    };
  }

  /** A regular expression typed without delimiters. */
  public static function pattern(string $expression): string
  {
    return '~'.str_replace('~', '\~', $expression).'~u';
  }
}
