<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Refuses the addresses of its rules. CaptureHttpClient puts it under Symfony's
 * NoPrivateNetworkHttpClient, which follows the redirects itself: each one is a request here.
 */
final class BlockedUrlHttpClient implements HttpClientInterface
{
  /** @param list<array<string, mixed>> $rules */
  public function __construct(private HttpClientInterface $client, private readonly array $rules)
  {
  }

  public function request(string $method, string $url, array $options = []): ResponseInterface
  {
    $query = is_array($options['query'] ?? null) ? $options['query'] : [];
    if (null !== $rule = UrlBlocklist::find($this->rules, UrlBlocklist::withQuery($url, $query))) {
      throw new BlockedUrlException($rule);
    }

    return $this->client->request($method, $url, $options);
  }

  public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
  {
    return $this->client->stream($responses, $timeout);
  }

  public function withOptions(array $options): static
  {
    $clone = clone $this;
    $clone->client = $this->client->withOptions($options);

    return $clone;
  }
}
