<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpClient\Exception\TransportException;

/** A request, or a redirect, to an address a rule forbids, see UrlBlocklist. */
final class BlockedUrlException extends TransportException
{
  /** @param array<string, mixed> $rule */
  public function __construct(public readonly array $rule)
  {
    // Without the URL, which may hold a secret.
    parent::__construct('This address is blocked by a rule.');
  }

  public static function in(?\Throwable $exception): ?self
  {
    while ($exception !== null && !$exception instanceof self) {
      $exception = $exception->getPrevious();
    }

    return $exception;
  }
}
