<?php

declare(strict_types=1);

namespace App\Check;

/**
 * A verification run on each capture of a schedule. Stored as an array in
 * CaptureSchedule::$checks: ['kind', 'target', 'path', 'operator', 'value', 'connector'].
 *
 * - kind "path" compares one value of the capture with an operator. Its target
 *   is the content (path in the captured data), the HTTP status, the response
 *   time in milliseconds or the size of the content in bytes (no path), or a
 *   response header (path = header name, any case).
 * - kind "js" runs the JavaScript code in value in App\Check\JavaScriptSandbox.
 * - kind "ai" asks an AI connector whether the capture meets the rule written
 *   in value; connector is one of the owner's connectors, or null for the
 *   schedule's connector.
 * - kind "schema" checks that the content conforms to the JSON Schema in value,
 *   or, when value is null, to the response schema of the captured source
 *   (Source::$responseSchema, from an OpenAPI import), see JsonSchemaChecker.
 *
 * A path names a value in the captured data: keys separated by dots, with [n]
 * for a list item (from 0 in JSON) or for the n-th element of that name in
 * HTML and XML (from 1), for example "data.items[0].status" or "html.body[1].h1[1].#text".
 *
 * @phpstan-type Rule array{kind: string, target: ?string, path: ?string, operator: ?string, value: ?string, connector: ?int}
 */
final class CheckRule
{
  public const KIND_PATH = 'path';
  public const KIND_AI = 'ai';
  public const KIND_JS = 'js';
  public const KIND_SCHEMA = 'schema';
  public const KINDS = [self::KIND_PATH, self::KIND_SCHEMA, self::KIND_JS, self::KIND_AI];

  public const TARGET_CONTENT = 'content';
  public const TARGET_STATUS = 'status';
  public const TARGET_HEADER = 'header';
  public const TARGET_DURATION = 'duration';
  public const TARGET_SIZE = 'size';
  public const TARGETS = [self::TARGET_CONTENT, self::TARGET_STATUS, self::TARGET_HEADER, self::TARGET_DURATION, self::TARGET_SIZE];
  /** Targets that are one number of the response, without a path. */
  public const MEASURES = [self::TARGET_STATUS, self::TARGET_DURATION, self::TARGET_SIZE];

  public const OPERATORS = ['exists', 'missing', 'equals', 'not_equals', 'contains', 'not_contains', 'matches', 'gte', 'lte'];
  /** Operators that compare with nothing. */
  public const UNARY = ['exists', 'missing'];
  public const NUMERIC = ['gte', 'lte'];

  public const MAX_RULES = 20;
  public const MAX_LENGTH = 500;
  public const MAX_CODE_LENGTH = 5000;

  /**
   * Cleans a rule from the form: trimmed strings, and only what its kind uses.
   * Rules saved before targets and connectors existed read as content rules
   * and as rules on the schedule's connector.
   *
   * @param array<string, mixed> $rule
   *
   * @return array{kind: string, target: ?string, path: ?string, operator: ?string, value: ?string, connector: ?int}
   */
  public static function normalize(array $rule): array
  {
    $text = static fn (string $name): ?string => isset($rule[$name]) && is_scalar($rule[$name]) && trim((string) $rule[$name]) !== ''
      ? trim((string) $rule[$name])
      : null;
    $kind = in_array($text('kind'), self::KINDS, true) ? $text('kind') : self::KIND_PATH;
    $empty = ['kind' => $kind, 'target' => null, 'path' => null, 'operator' => null, 'value' => null, 'connector' => null];
    if ($kind === self::KIND_AI) {
      $connector = $text('connector');

      return array_replace($empty, ['value' => $text('value'), 'connector' => ctype_digit((string) $connector) ? (int) $connector : null]);
    }
    if ($kind === self::KIND_SCHEMA) {
      // Null: the schema of each captured source.
      return array_replace($empty, ['value' => $text('value')]);
    }
    if ($kind === self::KIND_JS) {
      // The code keeps its indentation: only blank lines around it go.
      $code = isset($rule['value']) && is_string($rule['value']) ? trim(str_replace("\r\n", "\n", $rule['value']), "\n\r") : '';

      return array_replace($empty, ['value' => trim($code) === '' ? null : $code]);
    }
    $target = in_array($text('target'), self::TARGETS, true) ? $text('target') : self::TARGET_CONTENT;
    $operator = $text('operator');

    return array_replace($empty, [
      'target' => $target,
      'path' => in_array($target, self::MEASURES, true) ? null : $text('path'),
      'operator' => $operator,
      'value' => in_array($operator, self::UNARY, true) ? null : $text('value'),
    ]);
  }

  /**
   * Whether a row of the form holds nothing; such rows are dropped. A new row
   * is a content path rule, so only an untouched one is blank: a JavaScript or
   * AI rule was chosen, and without its code or text it is reported instead.
   */
  public static function isBlank(array $rule): bool
  {
    return $rule['kind'] === self::KIND_PATH && $rule['target'] === self::TARGET_CONTENT
      && $rule['value'] === null && $rule['path'] === null;
  }

  /**
   * The translation key of the first problem of a rule, or null when it can run.
   *
   * @param array{kind: string, target: ?string, path: ?string, operator: ?string, value: ?string, connector: ?int} $rule
   */
  public static function problem(array $rule): ?string
  {
    if ($rule['kind'] === self::KIND_SCHEMA) {
      return $rule['value'] === null ? null : JsonSchemaChecker::problem($rule['value']);
    }
    if ($rule['kind'] === self::KIND_JS) {
      return match (true) {
        $rule['value'] === null => 'error.check_js_code_required',
        mb_strlen($rule['value']) > self::MAX_CODE_LENGTH => 'error.check_code_too_long',
        default => null,
      };
    }
    if ($rule['kind'] === self::KIND_AI) {
      return match (true) {
        $rule['value'] === null => 'error.check_ai_rule_required',
        mb_strlen($rule['value']) > self::MAX_LENGTH => 'error.check_too_long',
        default => null,
      };
    }

    return match (true) {
      $rule['path'] === null && $rule['target'] === self::TARGET_CONTENT => 'error.check_path_required',
      $rule['path'] === null && $rule['target'] === self::TARGET_HEADER => 'error.check_header_required',
      $rule['path'] !== null && $rule['target'] === self::TARGET_HEADER && !preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $rule['path']) => 'error.check_header_invalid',
      mb_strlen((string) $rule['path']) > self::MAX_LENGTH => 'error.check_too_long',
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
