<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Typed reads in a decoded document, JSON objects as objects: a value of the
 * wrong type reads as missing, so a malformed file cannot break the import.
 */
final class Nodes
{
  /** References followed in a row before giving up: a loop of $ref ends there. */
  private const int MAX_HOPS = 10;

  public static function object(?object $node, string $key): ?object
  {
    $value = $node === null || !property_exists($node, $key) ? null : $node->{$key};

    return is_object($value) ? $value : null;
  }

  /** @return list<mixed> */
  public static function list(?object $node, string $key): array
  {
    $value = $node === null || !property_exists($node, $key) ? null : $node->{$key};

    return is_array($value) && array_is_list($value) ? $value : [];
  }

  /** A string that is not blank, trimmed. */
  public static function text(?object $node, string $key): ?string
  {
    $value = $node === null || !property_exists($node, $key) ? null : $node->{$key};

    return is_string($value) && trim($value) !== '' ? trim($value) : null;
  }

  public static function scalar(?object $node, string $key): string|int|float|bool|null
  {
    $value = $node === null || !property_exists($node, $key) ? null : $node->{$key};

    return is_scalar($value) ? $value : null;
  }

  /**
   * The node a local reference ("#/components/parameters/id") points to, or the
   * node itself; an empty object for a reference that does not resolve.
   */
  public static function resolve(object $document, object $node): object
  {
    for ($hops = 0; is_string($node->{'$ref'} ?? null); ++$hops) {
      $target = $hops < self::MAX_HOPS ? self::pointer($document, $node->{'$ref'}) : null;
      if (!is_object($target)) {
        return new \stdClass();
      }
      $node = $target;
    }

    return $node;
  }

  /** The value at a local JSON pointer, "#/a/b~1c", or null. */
  public static function pointer(object $document, string $reference): mixed
  {
    if (!str_starts_with($reference, '#/')) {
      return null;
    }
    $current = $document;
    foreach (explode('/', substr($reference, 2)) as $segment) {
      $segment = strtr(rawurldecode($segment), ['~1' => '/', '~0' => '~']);
      if (is_object($current) && property_exists($current, $segment)) {
        $current = $current->{$segment};
      } elseif (is_array($current) && ctype_digit($segment) && array_key_exists((int) $segment, $current)) {
        $current = $current[(int) $segment];
      } else {
        return null;
      }
    }

    return $current;
  }
}
