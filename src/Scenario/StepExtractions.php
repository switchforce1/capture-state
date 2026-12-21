<?php

declare(strict_types=1);

namespace App\Scenario;

use App\Check\ContentChecker;
use App\Entity\ScenarioStep;
use App\Entity\Snapshot;

/**
 * The values a step of a scenario hands on to the next ones, as
 * {{steps.<step>.<name>}}. Written one per line, "name = where":
 * - a capture reads its content ("data.token", "content:data.token"),
 *   a response header ("header:Location") or its status ("status");
 * - a journey reads its last page: the text of an element ("text:#token"),
 *   the value of a field ("value:input[name=id]"), an attribute
 *   ("attr:a.next@href") or the address ("url"); a script may also hand one
 *   on with keep("name", value).
 * The values stay in memory for the length of the run: never stored, and
 * masked like secrets in what the next steps record.
 */
final class StepExtractions
{
  /** Also the HTML pattern of the form: \- escaped, as its v flag requires. */
  public const string NAME_PATTERN = '[A-Za-z_][A-Za-z0-9_\-]{0,23}';
  public const int MAX_PER_STEP = 10;
  public const int MAX_PATH_LENGTH = 300;
  /** A longer value is cut: tokens and identifiers are shorter. */
  public const int MAX_VALUE_LENGTH = 4096;

  public const string FROM_CONTENT = 'content';
  public const string FROM_HEADER = 'header';
  public const string FROM_STATUS = 'status';
  public const string FROM_TEXT = 'text';
  public const string FROM_VALUE = 'value';
  public const string FROM_ATTR = 'attr';
  public const string FROM_URL = 'url';
  public const array CAPTURE = [self::FROM_CONTENT, self::FROM_HEADER, self::FROM_STATUS];
  public const array JOURNEY = [self::FROM_TEXT, self::FROM_VALUE, self::FROM_ATTR, self::FROM_URL];

  /** The variable a later step uses for this value. */
  public static function variable(string $step, string $name): string
  {
    return 'steps.'.$step.'.'.$name;
  }

  /**
   * @return array{list<array{name: string, from: string, path: ?string}>, list<array{key: string, line: int}>}
   *         the extractions read, and the problems, by line
   */
  public static function parse(?string $text, string $kind): array
  {
    $extractions = [];
    $problems = [];
    $names = [];
    foreach (preg_split('/\R/', (string) $text) ?: [] as $index => $line) {
      $line = trim($line);
      if ($line === '' || str_starts_with($line, '#')) {
        continue;
      }
      $number = $index + 1;
      if (!preg_match('/^('.self::NAME_PATTERN.')\s*=\s*(.+)$/', $line, $matches)) {
        $problems[] = ['key' => 'scenario.error.extraction_invalid', 'line' => $number];
        continue;
      }
      [, $name, $where] = $matches;
      if (isset($names[strtolower($name)])) {
        $problems[] = ['key' => 'scenario.error.extraction_duplicate', 'line' => $number];
        continue;
      }
      $extraction = self::where(trim($where), $kind);
      if ($extraction === null) {
        $problems[] = ['key' => $kind === ScenarioStep::KIND_JOURNEY ? 'scenario.error.extraction_journey' : 'scenario.error.extraction_capture', 'line' => $number];
        continue;
      }
      $names[strtolower($name)] = true;
      $extractions[] = ['name' => $name] + $extraction;
    }
    if (count($extractions) > self::MAX_PER_STEP) {
      $problems[] = ['key' => 'scenario.error.too_many_extractions', 'line' => 0];
    }

    return [$extractions, $problems];
  }

  /** @param list<array{name: string, from: string, path: ?string}> $extractions */
  public static function format(array $extractions): string
  {
    return implode("\n", array_map(static fn (array $extraction): string => sprintf(
      '%s = %s',
      $extraction['name'],
      match ($extraction['from']) {
        self::FROM_STATUS, self::FROM_URL => $extraction['from'],
        self::FROM_CONTENT => (string) $extraction['path'],
        default => $extraction['from'].':'.$extraction['path'],
      },
    ), $extractions));
  }

  /**
   * The values of a capture, keyed by their variable.
   *
   * @param list<array{name: string, from: string, path: ?string}> $extractions
   *
   * @return array{array<string, string>, list<string>} the values found, and the variables not found
   */
  public static function fromCapture(string $step, array $extractions, Snapshot $snapshot): array
  {
    $values = [];
    $missing = [];
    foreach ($extractions as $extraction) {
      $value = match ($extraction['from']) {
        self::FROM_STATUS => $snapshot->getStatusCode(),
        self::FROM_HEADER => $snapshot->getResponseHeaders()[strtolower((string) $extraction['path'])][0] ?? null,
        default => self::content($snapshot, (string) $extraction['path']),
      };
      $variable = self::variable($step, $extraction['name']);
      if ($value === null) {
        $missing[] = $variable;
      } else {
        $values[$variable] = self::text($value);
      }
    }

    return [$values, $missing];
  }

  /**
   * The values a journey's runner read, keyed by their variable.
   *
   * @param list<array{name: string, from: string, path: ?string}> $extractions
   * @param array<string, mixed>                                   $read        by name, from the runner
   *
   * @return array{array<string, string>, list<string>} the values found, and the variables not found
   */
  public static function fromJourney(string $step, array $extractions, array $read): array
  {
    $values = [];
    $missing = [];
    foreach ($extractions as $extraction) {
      $variable = self::variable($step, $extraction['name']);
      if (is_scalar($read[$extraction['name']] ?? null)) {
        $values[$variable] = self::text($read[$extraction['name']]);
      } else {
        $missing[] = $variable;
      }
    }
    // Values handed on by the script, keep("name", value).
    foreach ($read as $name => $value) {
      if (is_string($name) && preg_match('/^'.self::NAME_PATTERN.'$/', $name) === 1 && is_scalar($value)) {
        $values[self::variable($step, $name)] ??= self::text($value);
      }
    }

    return [$values, $missing];
  }

  /** @return array{from: string, path: ?string}|null */
  private static function where(string $where, string $kind): ?array
  {
    if (strlen($where) > self::MAX_PATH_LENGTH) {
      return null;
    }
    [$from, $path] = array_pad(explode(':', $where, 2), 2, null);
    $from = strtolower(trim((string) $from));
    $path = $path === null ? null : trim($path);
    if ($kind === ScenarioStep::KIND_JOURNEY) {
      return match (true) {
        $from === self::FROM_URL && $path === null => ['from' => self::FROM_URL, 'path' => null],
        in_array($from, [self::FROM_TEXT, self::FROM_VALUE], true) && $path !== null && $path !== '' => ['from' => $from, 'path' => $path],
        // attr:selector@name: the last @ separates them, selectors may hold one.
        $from === self::FROM_ATTR && $path !== null && preg_match('/^(.+)@([A-Za-z_:][A-Za-z0-9_:.-]*)$/', $path) === 1 => ['from' => self::FROM_ATTR, 'path' => $path],
        default => null,
      };
    }

    return match (true) {
      $from === self::FROM_STATUS && $path === null => ['from' => self::FROM_STATUS, 'path' => null],
      $from === self::FROM_HEADER && $path !== null && preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $path) === 1 => ['from' => self::FROM_HEADER, 'path' => $path],
      $from === self::FROM_CONTENT && $path !== null && $path !== '' => ['from' => self::FROM_CONTENT, 'path' => $path],
      // A bare path reads the content; "data.items[0].id" holds no colon.
      $path === null => ['from' => self::FROM_CONTENT, 'path' => $where],
      default => null,
    };
  }

  private static function content(Snapshot $snapshot, string $path): mixed
  {
    $data = $snapshot->getData();
    if ($data === null) {
      // Not JSON nor a page: only the whole text.
      return trim($path) === '$' ? $snapshot->getRawData() : null;
    }
    [$found, $value] = new ContentChecker()->resolve($data, $path);

    return $found ? $value : null;
  }

  private static function text(mixed $value): string
  {
    $text = match (true) {
      is_bool($value) => $value ? 'true' : 'false',
      is_scalar($value) => (string) $value,
      default => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
    };

    return mb_substr($text, 0, self::MAX_VALUE_LENGTH);
  }
}
