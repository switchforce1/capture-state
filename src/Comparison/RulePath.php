<?php

declare(strict_types=1);

namespace App\Comparison;

/**
 * A path of a comparison rule, such as data.meta.generatedAt, items[*].updatedAt,
 * **.requestId or @headers.x-request-id, matched against the paths of the compared
 * values. Segments are separated by dots; "name[n]" stands for "name.n", which also
 * matches the keys of HTML and XML trees (div[2]). "*" matches one segment, "**" any
 * number of them. A path aims at the content, "@headers." at the compared headers and
 * "@status" at the HTTP status.
 */
final class RulePath
{
  public const string HEADERS = '@headers';
  public const string STATUS = '@status';
  public const int MAX_LENGTH = 300;

  /** @param list<string> $segments */
  private function __construct(
    public readonly string $path,
    private readonly array $segments,
  ) {
  }

  /** @throws \InvalidArgumentException when the path is empty, too long or malformed */
  public static function parse(string $path): self
  {
    $path = trim($path);
    if ($path === '' || mb_strlen($path) > self::MAX_LENGTH || preg_match('/\s/u', $path)) {
      throw new \InvalidArgumentException('comparison_rules.error.path');
    }
    if ($path === self::STATUS) {
      return new self($path, ['status']);
    }
    $root = 'content';
    $rest = $path;
    if (str_starts_with($path, self::HEADERS.'.')) {
      $root = 'headers';
      // Compared headers are stored in lower case.
      $rest = strtolower(substr($path, strlen(self::HEADERS) + 1));
    } elseif (str_starts_with($path, '@')) {
      throw new \InvalidArgumentException('comparison_rules.error.path');
    }
    $segments = self::split($rest);
    if ($segments === null || ($root === 'headers' && count($segments) !== 1)) {
      throw new \InvalidArgumentException('comparison_rules.error.path');
    }

    return new self($path, [$root, ...$segments]);
  }

  /**
   * The segments of a key of the compared values: "div[2]" gives div and 2, like in a rule.
   *
   * @return list<string>
   */
  public static function keySegments(string|int $key): array
  {
    $key = (string) $key;
    if (preg_match('/^([^\[\]]*)((?:\[[^\[\]]+\])+)$/', $key, $match) !== 1) {
      return [$key];
    }
    preg_match_all('/\[([^\[\]]+)\]/', $match[2], $indexes);

    return [...($match[1] === '' ? [] : [$match[1]]), ...$indexes[1]];
  }

  /**
   * Whether the rule aims at this path of the compared values (status, headers, content...).
   *
   * @param list<string> $segments
   */
  public function matches(array $segments): bool
  {
    return self::glob($this->segments, 0, $segments, 0);
  }

  /** @return list<string>|null */
  private static function split(string $path): ?array
  {
    $segments = [];
    foreach (explode('.', $path) as $part) {
      if ($part === '') {
        return null;
      }
      if (preg_match('/^([^\[\]]*)((?:\[[^\[\]]+\])*)$/', $part, $match) !== 1) {
        return null;
      }
      if ($match[1] !== '') {
        $segments[] = $match[1];
      }
      preg_match_all('/\[([^\[\]]+)\]/', $match[2], $indexes);
      array_push($segments, ...$indexes[1]);
      if ($match[1] === '' && $indexes[1] === []) {
        return null;
      }
    }

    return $segments;
  }

  /**
   * @param list<string> $pattern
   * @param list<string> $segments
   */
  private static function glob(array $pattern, int $p, array $segments, int $s): bool
  {
    while ($p < count($pattern)) {
      if ($pattern[$p] === '**') {
        // Any number of segments, the shortest first.
        for ($skip = $s; $skip <= count($segments); ++$skip) {
          if (self::glob($pattern, $p + 1, $segments, $skip)) {
            return true;
          }
        }

        return false;
      }
      if ($s >= count($segments) || ($pattern[$p] !== '*' && $pattern[$p] !== $segments[$s])) {
        return false;
      }
      ++$p;
      ++$s;
    }

    return $s === count($segments);
  }
}
