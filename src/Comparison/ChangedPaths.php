<?php

declare(strict_types=1);

namespace App\Comparison;

use App\Entity\Comparison;

/**
 * The changed paths of a comparison, as rule paths (see RulePath), each with the
 * path an ignore rule would most likely use: list indexes and item identities
 * become "[*]". The comparison page offers to ignore them.
 */
final class ChangedPaths
{
  public const int MAX = 200;

  /** @return list<array{path: string, suggestion: string}> */
  public static function of(Comparison $comparison): array
  {
    try {
      $data = json_decode((string) $comparison->getMainData(), false, 1024, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
      return [];
    }
    if (!$data instanceof \stdClass) {
      return [];
    }
    $withResponse = $comparison->getSnapshot1()?->getStatusCode() !== null && $comparison->getSnapshot2()?->getStatusCode() !== null;
    $leaves = [];
    self::walk($data->snapshot1 ?? null, $data->snapshot2 ?? null, [], $leaves);

    $paths = [];
    foreach ($leaves as $keys) {
      $path = self::path($keys, $withResponse);
      if ($path !== null && !isset($paths[$path[0]])) {
        $paths[$path[0]] = ['path' => $path[0], 'suggestion' => $path[1]];
      }
      if (count($paths) >= self::MAX) {
        break;
      }
    }

    return array_values($paths);
  }

  /**
   * @param list<string>       $keys
   * @param list<list<string>> $leaves
   */
  private static function walk(mixed $left, mixed $right, array $keys, array &$leaves): void
  {
    // Projections nest objects down to the changed values; anything else is a leaf.
    if (!($left instanceof \stdClass || $right instanceof \stdClass) || ($keys !== [] && !($left instanceof \stdClass && $right instanceof \stdClass))) {
      $leaves[] = $keys;

      return;
    }
    $left = (array) ($left ?? []);
    $right = (array) ($right ?? []);
    foreach (array_keys($left + $right) as $key) {
      if (count($leaves) >= self::MAX * 2) {
        return;
      }
      self::walk($left[$key] ?? null, $right[$key] ?? null, [...$keys, (string) $key], $leaves);
    }
  }

  /**
   * @param list<string> $keys
   *
   * @return array{string, string}|null the path and its suggestion, null when a key cannot be written
   */
  private static function path(array $keys, bool $withResponse): ?array
  {
    if ($withResponse) {
      $root = array_shift($keys);
      if ($root === 'status') {
        return [RulePath::STATUS, RulePath::STATUS];
      }
      if ($root === 'headers') {
        return $keys === [] ? null : [RulePath::HEADERS.'.'.$keys[0], RulePath::HEADERS.'.'.$keys[0]];
      }
      if ($root !== 'content') {
        return null;
      }
    }
    if ($keys === []) {
      return null;
    }
    $path = $suggestion = '';
    foreach ($keys as $key) {
      if ($key === '' || preg_match('/[\s.]/u', $key) === 1) {
        return null;
      }
      $item = ctype_digit($key) || preg_match('/^\[[^\[\]]+\]$/', $key) === 1;
      if ($item) {
        $path .= ctype_digit($key) ? '['.$key.']' : $key;
        $suggestion .= '[*]';
      } elseif (preg_match('/^[^\[\]]+(\[[^\[\]]+\])*$/', $key) === 1) {
        $path .= ($path === '' ? '' : '.').$key;
        $suggestion .= ($suggestion === '' ? '' : '.').$key;
      } else {
        return null;
      }
    }

    return [$path, $suggestion];
  }
}
