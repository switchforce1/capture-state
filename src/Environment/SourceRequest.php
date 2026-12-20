<?php

declare(strict_types=1);

namespace App\Environment;

use App\Entity\Environment;

/**
 * The request of a source once the variables of its environment are substituted:
 * what a capture, an endpoint test or a journey sends. It holds secrets in clear:
 * never store, display or send it anywhere but to the source.
 */
final readonly class SourceRequest
{
  public function __construct(
    public string $url,
    public string $method,
    public ?string $headers,
    public ?string $cookies,
    public ?string $query,
    public ?string $body,
    public ?string $options,
    public ?Environment $environment,
  ) {
  }
}
