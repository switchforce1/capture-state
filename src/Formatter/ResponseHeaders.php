<?php

declare(strict_types=1);

namespace App\Formatter;

/**
 * Response headers of a capture, as stored and as compared.
 *
 * A capture keeps every header it received. Comparisons and AI analyses leave
 * out those that change on every response (date, cache, tracing, cookies,
 * length, connection), or nearly every comparison would show a difference.
 */
final class ResponseHeaders
{
  /** Lowercase names of the headers comparisons ignore. */
  public const VOLATILE = [
    'age',
    'cf-cache-status',
    'cf-ray',
    'connection',
    'content-length',
    'date',
    'etag',
    'expires',
    'keep-alive',
    'last-modified',
    'nel',
    'report-to',
    'request-id',
    'server-timing',
    'set-cookie',
    'traceparent',
    'transfer-encoding',
    'via',
    'x-amz-cf-id',
    'x-amz-cf-pop',
    'x-amz-id-2',
    'x-amz-request-id',
    'x-amzn-requestid',
    'x-amzn-trace-id',
    'x-b3-traceid',
    'x-cache',
    'x-cache-hits',
    'x-correlation-id',
    'x-debug-token',
    'x-debug-token-link',
    'x-request-id',
    'x-response-time',
    'x-runtime',
    'x-served-by',
    'x-timer',
    'x-trace-id',
    'x-varnish',
  ];

  /**
   * Headers as stored on a capture: lowercase names in alphabetical order, each with its values.
   *
   * @param array<string, list<string>|string> $headers
   *
   * @return array<string, list<string>>
   */
  public function normalize(array $headers): array
  {
    $normalized = [];
    foreach ($headers as $name => $values) {
      $name = strtolower(trim((string) $name));
      if ($name === '') {
        continue;
      }
      foreach ((array) $values as $value) {
        $normalized[$name][] = (string) $value;
      }
    }
    ksort($normalized, SORT_STRING);

    return $normalized;
  }

  /**
   * Headers compared between two captures, without the volatile ones; a
   * header received once is a string, a repeated one a list.
   *
   * @param array<string, list<string>|string> $headers
   *
   * @return array<string, string|list<string>>
   */
  public function comparable(array $headers): array
  {
    $comparable = [];
    foreach ($this->normalize($headers) as $name => $values) {
      if (!in_array($name, self::VOLATILE, true)) {
        $comparable[$name] = count($values) === 1 ? $values[0] : $values;
      }
    }

    return $comparable;
  }
}
