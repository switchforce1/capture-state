<?php

declare(strict_types=1);

namespace App\Check;

/**
 * Runs the path rules of a schedule on the data of one capture. The AI rules
 * are answered by AiContentVerifier.
 */
final class ContentChecker
{
  /**
   * @param array{kind: string, path: ?string, operator: ?string, value: ?string} $rule
   *
   * @return array{passed: bool, actual: ?string}
   */
  public function check(array $rule, mixed $data): array
  {
    [$found, $value] = $this->resolve($data, (string) $rule['path']);
    $actual = $found ? $this->display($value) : null;
    $expected = (string) $rule['value'];

    $passed = match ($rule['operator']) {
      'exists' => $found,
      'missing' => !$found,
      'equals' => $found && $this->equals($value, $expected),
      'not_equals' => $found && !$this->equals($value, $expected),
      'contains' => $found && $this->contains($value, $expected),
      'not_contains' => $found && !$this->contains($value, $expected),
      'matches' => $found && is_scalar($value) && preg_match(CheckRule::pattern($expected), $this->text($value)) === 1,
      'gte' => $found && is_numeric($value) && (float) $value >= (float) $expected,
      'lte' => $found && is_numeric($value) && (float) $value <= (float) $expected,
      default => false,
    };

    return ['passed' => $passed, 'actual' => $actual];
  }

  /**
   * Follows a path such as "data.items[0].status". A key that holds dots or
   * brackets itself is matched first as a whole.
   *
   * @return array{bool, mixed} whether the path exists, and its value
   */
  public function resolve(mixed $data, string $path): array
  {
    $path = trim($path);
    if ($path === '' || $path === '$') {
      return [true, $data];
    }
    if (is_array($data) && array_key_exists($path, $data)) {
      return [true, $data[$path]];
    }

    $current = $data;
    foreach (explode('.', preg_replace('/^\$\.?/', '', $path)) as $segment) {
      if (is_array($current) && array_key_exists($segment, $current)) {
        $current = $current[$segment];
        continue;
      }
      if (!preg_match('/^(.*?)((?:\[\d+\])+)$/', $segment, $matches)) {
        return [false, null];
      }
      if ($matches[1] !== '') {
        if (!is_array($current) || !array_key_exists($matches[1], $current)) {
          return [false, null];
        }
        $current = $current[$matches[1]];
      }
      preg_match_all('/\[(\d+)\]/', $matches[2], $indexes);
      foreach ($indexes[1] as $index) {
        if (!is_array($current) || !array_key_exists((int) $index, $current)) {
          return [false, null];
        }
        $current = $current[(int) $index];
      }
    }

    return [true, $current];
  }

  private function equals(mixed $value, string $expected): bool
  {
    if (is_numeric($value) && is_numeric($expected)) {
      return (float) $value === (float) $expected;
    }

    return $this->text($value) === $expected;
  }

  /** Text for a string, an item for a list, a key or value for an object. */
  private function contains(mixed $value, string $expected): bool
  {
    if (!is_array($value)) {
      return str_contains($this->text($value), $expected);
    }
    foreach ($value as $key => $item) {
      if ((string) $key === $expected || (!is_array($item) && $this->equals($item, $expected))) {
        return true;
      }
    }

    return false;
  }

  private function text(mixed $value): string
  {
    return match (true) {
      $value === null => 'null',
      is_bool($value) => $value ? 'true' : 'false',
      is_scalar($value) => (string) $value,
      default => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
    };
  }

  /** The value shown in the run history, shortened. */
  private function display(mixed $value): string
  {
    $text = $this->text($value);

    return mb_strlen($text) > 120 ? mb_substr($text, 0, 117).'…' : $text;
  }
}
