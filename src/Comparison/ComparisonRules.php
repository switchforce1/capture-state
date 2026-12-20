<?php

declare(strict_types=1);

namespace App\Comparison;

/**
 * The comparison rules of a collection or a source: paths to ignore, numeric and
 * date tolerances, and lists compared without their order. They are written one per
 * line, the keyword first (in English or in French):
 *
 *     ignore data.meta.generatedAt
 *     ignore items[*].updatedAt
 *     number items[*].price 1%       (or an absolute gap: number total 0.5)
 *     date **.updatedAt 5m           (s, m, h or d)
 *     unordered items id             (the identity key is optional)
 *
 * and stored as a list of rules (see toArray()). Only what is left once they are
 * applied is a difference, see App\Builder\ComparisonBuilder.
 */
final class ComparisonRules
{
  public const string IGNORE = 'ignore';
  public const string NUMBER = 'number';
  public const string DATE = 'date';
  public const string UNORDERED = 'unordered';
  public const int MAX_RULES = 100;

  /** French keywords, also accepted. */
  private const array ALIASES = ['ignorer' => self::IGNORE, 'nombre' => self::NUMBER, 'sans-ordre' => self::UNORDERED];
  private const array UNITS = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400];

  /** @param list<array{kind: string, path: RulePath, percent?: float, absolute?: float, seconds?: int, key?: string}> $rules */
  private function __construct(private readonly array $rules)
  {
  }

  public static function none(): self
  {
    return new self([]);
  }

  /**
   * The stored rules of a collection and of its sources, together. Rules that no
   * longer parse are left out rather than failing a comparison.
   *
   * @param list<array<string, mixed>|null>|null ...$lists
   */
  public static function fromArrays(?array ...$lists): self
  {
    $rules = [];
    foreach ($lists as $list) {
      foreach ($list ?? [] as $rule) {
        try {
          $rules[] = self::rule($rule);
        } catch (\InvalidArgumentException) {
        }
      }
    }

    return new self($rules);
  }

  /**
   * @throws RulesSyntaxException with the line and the translation key of the first error
   */
  public static function fromText(?string $text): self
  {
    $rules = [];
    foreach (preg_split('/\R/u', (string) $text) as $index => $line) {
      $line = trim($line);
      if ($line === '' || str_starts_with($line, '#')) {
        continue;
      }
      $words = preg_split('/\s+/u', $line);
      $kind = strtolower($words[0]);
      $kind = self::ALIASES[$kind] ?? $kind;
      try {
        $rules[] = self::rule(match ($kind) {
          self::IGNORE => count($words) === 2 ? ['kind' => $kind, 'path' => $words[1]] : throw new \InvalidArgumentException('comparison_rules.error.ignore'),
          self::NUMBER => count($words) === 3 ? ['kind' => $kind, 'path' => $words[1], ...self::numberTolerance($words[2])] : throw new \InvalidArgumentException('comparison_rules.error.number'),
          self::DATE => count($words) === 3 ? ['kind' => $kind, 'path' => $words[1], 'seconds' => self::seconds($words[2])] : throw new \InvalidArgumentException('comparison_rules.error.date'),
          self::UNORDERED => in_array(count($words), [2, 3], true) ? ['kind' => $kind, 'path' => $words[1], ...(isset($words[2]) ? ['key' => $words[2]] : [])] : throw new \InvalidArgumentException('comparison_rules.error.unordered'),
          default => throw new \InvalidArgumentException('comparison_rules.error.kind'),
        });
      } catch (\InvalidArgumentException $exception) {
        throw new RulesSyntaxException($exception->getMessage(), $index + 1);
      }
      if (count($rules) > self::MAX_RULES) {
        throw new RulesSyntaxException('comparison_rules.error.too_many', $index + 1, ['max' => self::MAX_RULES]);
      }
    }

    return new self($rules);
  }

  public function isEmpty(): bool
  {
    return $this->rules === [];
  }

  /** @return list<array<string, mixed>> for the JSON columns */
  public function toArray(): array
  {
    return array_map(static fn (array $rule): array => ['path' => $rule['path']->path] + $rule, $this->rules);
  }

  /** The rules as the form shows them, one per line. */
  public function toText(): string
  {
    return implode("\n", array_map(static fn (array $rule): string => match ($rule['kind']) {
      self::NUMBER => sprintf('%s %s %s', $rule['kind'], $rule['path']->path, isset($rule['percent']) ? self::number($rule['percent']).'%' : self::number($rule['absolute'])),
      self::DATE => sprintf('%s %s %s', $rule['kind'], $rule['path']->path, self::duration($rule['seconds'])),
      self::UNORDERED => rtrim(sprintf('%s %s %s', $rule['kind'], $rule['path']->path, $rule['key'] ?? '')),
      default => sprintf('%s %s', $rule['kind'], $rule['path']->path),
    }, $this->rules));
  }

  /** These rules and an ignore rule for the path, unless it is already ignored. */
  public function withIgnored(RulePath $path): self
  {
    foreach ($this->rules as $rule) {
      if ($rule['kind'] === self::IGNORE && $rule['path']->path === $path->path) {
        return $this;
      }
    }

    return new self([...$this->rules, ['kind' => self::IGNORE, 'path' => $path]]);
  }

  /** @param list<string> $segments */
  public function ignores(array $segments): bool
  {
    return $this->find(self::IGNORE, $segments) !== null;
  }

  /**
   * Whether two different scalar values at this path are close enough for a tolerance.
   *
   * @param list<string> $segments
   */
  public function tolerates(array $segments, mixed $left, mixed $right): bool
  {
    $number = $this->find(self::NUMBER, $segments);
    if ($number !== null && is_numeric($left) && is_numeric($right) && !is_string($left) === !is_string($right)) {
      $gap = abs((float) $left - (float) $right);
      $allowed = isset($number['percent'])
        ? $number['percent'] / 100 * max(abs((float) $left), abs((float) $right))
        : $number['absolute'];

      return $gap <= $allowed + 1e-9;
    }
    $date = $this->find(self::DATE, $segments);
    if ($date !== null) {
      $times = [self::time($left), self::time($right)];

      return !in_array(null, $times, true) && abs($times[0] - $times[1]) <= $date['seconds'];
    }

    return false;
  }

  /**
   * The rule comparing the list at this path without its order, if any.
   *
   * @param list<string> $segments
   *
   * @return array{key?: string}|null
   */
  public function unordered(array $segments): ?array
  {
    return $this->find(self::UNORDERED, $segments);
  }

  /**
   * @param list<string> $segments
   *
   * @return array<string, mixed>|null
   */
  private function find(string $kind, array $segments): ?array
  {
    foreach ($this->rules as $rule) {
      if ($rule['kind'] === $kind && $rule['path']->matches($segments)) {
        return $rule;
      }
    }

    return null;
  }

  /**
   * @param mixed $rule a stored rule, or one parsed from a line
   *
   * @return array<string, mixed>
   */
  private static function rule(mixed $rule): array
  {
    if (!is_array($rule) || !is_string($rule['path'] ?? null) || !in_array($rule['kind'] ?? null, [self::IGNORE, self::NUMBER, self::DATE, self::UNORDERED], true)) {
      throw new \InvalidArgumentException('comparison_rules.error.kind');
    }
    $parsed = ['kind' => $rule['kind'], 'path' => RulePath::parse($rule['path'])];
    switch ($rule['kind']) {
      case self::NUMBER:
        $value = $rule['percent'] ?? $rule['absolute'] ?? null;
        if (!is_int($value) && !is_float($value) || $value < 0) {
          throw new \InvalidArgumentException('comparison_rules.error.number');
        }
        $parsed[isset($rule['percent']) ? 'percent' : 'absolute'] = (float) $value;
        break;
      case self::DATE:
        if (!is_int($rule['seconds'] ?? null) || $rule['seconds'] < 0) {
          throw new \InvalidArgumentException('comparison_rules.error.date');
        }
        $parsed['seconds'] = $rule['seconds'];
        break;
      case self::UNORDERED:
        if (isset($rule['key'])) {
          if (!is_string($rule['key']) || preg_match('/^[^\s.\[\]]+(\.[^\s.\[\]]+)*$/u', $rule['key']) !== 1) {
            throw new \InvalidArgumentException('comparison_rules.error.unordered');
          }
          $parsed['key'] = $rule['key'];
        }
        break;
    }

    return $parsed;
  }

  /** @return array{percent: float}|array{absolute: float} */
  private static function numberTolerance(string $value): array
  {
    $percent = str_ends_with($value, '%');
    $number = str_replace(',', '.', $percent ? substr($value, 0, -1) : $value);
    if (!is_numeric($number) || (float) $number < 0) {
      throw new \InvalidArgumentException('comparison_rules.error.number');
    }

    return [$percent ? 'percent' : 'absolute' => (float) $number];
  }

  private static function seconds(string $value): int
  {
    if (preg_match('/^(\d+)([smhd]?)$/', strtolower($value), $match) !== 1) {
      throw new \InvalidArgumentException('comparison_rules.error.date');
    }

    return (int) $match[1] * self::UNITS[$match[2] === '' ? 's' : $match[2]];
  }

  private static function duration(int $seconds): string
  {
    foreach (['d', 'h', 'm'] as $unit) {
      if ($seconds > 0 && $seconds % self::UNITS[$unit] === 0) {
        return ($seconds / self::UNITS[$unit]).$unit;
      }
    }

    return $seconds.'s';
  }

  private static function number(float $value): string
  {
    return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
  }

  /** A date as Unix seconds: a date text, or a number of seconds (milliseconds above 10^11). */
  private static function time(mixed $value): ?float
  {
    if (is_int($value) || is_float($value)) {
      return abs($value) > 1e11 ? $value / 1000 : (float) $value;
    }
    // A date has digits and separators: plain words never pass for "now" or "tomorrow".
    if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}|^\d{1,2}[\/.]\d{1,2}[\/.]\d{2,4}|\d{4} \d{2}:\d{2}/', trim($value)) !== 1) {
      return null;
    }
    try {
      $date = new \DateTimeImmutable($value);
    } catch (\Exception) {
      return null;
    }

    return (float) $date->format('U.u');
  }
}
