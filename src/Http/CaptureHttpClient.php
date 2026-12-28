<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * The HTTP client of the captures (SnapshotBuilder, hence the endpoint test too): a source must
 * not read the internal network (the database, pgAdmin, the cloud metadata at 169.254.169.254),
 * whose answer would become readable in the capture, the API, the MCP server and the AI chat.
 *
 * Every request goes through Symfony's NoPrivateNetworkHttpClient, which refuses private, loopback,
 * link-local and reserved addresses, after DNS resolution and after each redirect. CAPTURE_ALLOWED_HOSTS
 * (comma separated) lets some through, for local development: an IP or a CIDR subnet is allowed as is,
 * a host name by the addresses it resolves to when the request is sent.
 *
 * A request may also carry the network exceptions of an organization in its "extra" option
 * (EXCEPTIONS): they let through what NetworkExceptions accepts, within the ranges the operator
 * opened in CAPTURE_ORGANIZATION_RANGES.
 */
final class CaptureHttpClient implements HttpClientInterface
{
  /** What NoPrivateNetworkHttpClient says when it refuses an address. */
  private const BLOCKED = '/^(?:Host|IP) "(?<host>[^"]*)" is blocked for "(?<url>[^"]*)"\.$/';
  /** Key of the "extra" option holding the organization's exceptions, see NetworkExceptions. */
  public const string EXCEPTIONS = 'cheqgaps_network_exceptions';
  /** Key of the "extra" option holding the rules of the addresses to refuse, see UrlBlocklist. */
  public const string BLOCKED_URLS = 'cheqgaps_blocked_urls';

  /** @var list<string> */
  private array $allowedIps = [];
  /** @var list<string> */
  private array $allowedNames = [];
  /** @var \Closure(string): list<string> */
  private \Closure $resolve;

  /**
   * @param (\Closure(string): list<string>)|null $resolve the addresses of a host name, for the tests
   */
  public function __construct(
    private HttpClientInterface $client,
    string $allowedHosts = '',
    ?\Closure $resolve = null,
    private readonly NetworkExceptions $exceptions = new NetworkExceptions(),
  ) {
    foreach (preg_split('/[\s,]+/', strtolower($allowedHosts), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
      $address = trim($entry, '[]');
      if (filter_var(explode('/', $address, 2)[0], FILTER_VALIDATE_IP) !== false) {
        $this->allowedIps[] = $address;
      } else {
        $this->allowedNames[] = rtrim($entry, '.');
      }
    }
    $this->resolve = $resolve ?? self::dnsResolve(...);
  }

  /**
   * The refused host (or IP) and URL when the exception is a refusal of this client, null otherwise.
   *
   * @return array{host: string, url: string}|null
   */
  public static function blockedTarget(\Throwable $exception): ?array
  {
    if (!$exception instanceof TransportException || preg_match(self::BLOCKED, $exception->getMessage(), $match) !== 1) {
      return null;
    }

    return ['host' => $match['host'], 'url' => $match['url']];
  }

  public function request(string $method, string $url, array $options = []): ResponseInterface
  {
    // Behind a proxy, the proxy reaches the host itself: nothing here could check where it goes.
    if (($options['proxy'] ?? null) !== null) {
      throw new TransportException('The "proxy" option is not allowed for captures.');
    }

    $rules = $options['extra'][self::BLOCKED_URLS] ?? [];
    $rules = is_array($rules) ? $rules : [];
    unset($options['extra'][self::BLOCKED_URLS]);
    // Before any DNS query; the redirects and the query are checked by BlockedUrlHttpClient.
    if (null !== $rule = UrlBlocklist::find($rules, $url)) {
      throw new BlockedUrlException($rule);
    }

    $host = strtolower(rtrim(trim((string) parse_url($url, PHP_URL_HOST), '[]'), '.'));
    if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) === false && !isset($options['resolve'][$host])) {
      // Resolved once, here: the address checked is the address connected to.
      $addresses = ($this->resolve)($host);
      if ($addresses === []) {
        throw new TransportException(sprintf('Could not resolve host "%s".', $host));
      }
      $options['resolve'][$host] = $addresses[0];
    }

    $exceptions = $options['extra'][self::EXCEPTIONS] ?? [];
    unset($options['extra'][self::EXCEPTIONS]);

    return $this->guarded(is_array($exceptions) ? $exceptions : [], $rules)->request($method, $url, $options);
  }

  public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
  {
    return (new NoPrivateNetworkHttpClient($this->client))->stream($responses, $timeout);
  }

  public function withOptions(array $options): static
  {
    $clone = clone $this;
    $clone->client = $this->client->withOptions($options);

    return $clone;
  }

  /**
   * @param list<string> $exceptions the organization's, see NetworkExceptions
   * @param list<array<string, mixed>> $rules see UrlBlocklist
   */
  private function guarded(array $exceptions = [], array $rules = []): NoPrivateNetworkHttpClient
  {
    $allowList = $this->allowedIps;
    foreach ($this->allowedNames as $name) {
      array_push($allowList, ...($this->resolve)($name));
    }
    array_push($allowList, ...$this->exceptions->allowList($exceptions, $this->resolve));

    return new NoPrivateNetworkHttpClient($rules === [] ? $this->client : new BlockedUrlHttpClient($this->client, $rules), null, array_values(array_unique($allowList)));
  }

  /**
   * @return list<string>
   */
  private static function dnsResolve(string $host): array
  {
    $addresses = gethostbynamel($host) ?: [];
    foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
      $addresses[] = $record['ipv6'];
    }

    return array_values(array_unique($addresses));
  }
}
