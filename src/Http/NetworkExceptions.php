<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Network exceptions of an organization: internal hosts, IPs or CIDR subnets that
 * the captures of its collections and the webhooks of its members may reach
 * despite CaptureHttpClient, see Organization::$networkExceptions.
 *
 * Anyone can create an organization, so its owner never chooses freely: every
 * exception must lie within the ranges the operator opens in
 * CAPTURE_ORGANIZATION_RANGES (empty: the feature is off), and the loopback,
 * link-local and cloud metadata addresses are never allowed. A host name is
 * checked when a request is sent: only those of its addresses that pass go through.
 */
final class NetworkExceptions
{
  public const int MAX_ENTRIES = 20;
  /** Never reachable, whatever the operator opens: the application itself and the cloud metadata. */
  public const array ALWAYS_BLOCKED = [
    '0.0.0.0/8',
    '127.0.0.0/8',
    '169.254.0.0/16',
    '100.100.100.200/32', // Alibaba Cloud metadata, inside 100.64.0.0/10
    '::/128',
    '::1/128',
    '::ffff:0:0/96',      // IPv4-mapped: the IPv4 host is what is checked
    'fe80::/10',
    'fd00:ec2::254/128',  // AWS metadata over IPv6, inside fc00::/7
  ];
  private const string HOST_NAME = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

  /** @var list<string> */
  private array $ranges = [];

  public function __construct(#[Autowire(env: 'CAPTURE_ORGANIZATION_RANGES')] string $ranges = '')
  {
    foreach (preg_split('/[\s,]+/', strtolower($ranges), -1, PREG_SPLIT_NO_EMPTY) as $range) {
      $range = self::cidr($range);
      if ($range !== null) {
        $this->ranges[] = $range;
      }
    }
  }

  public function enabled(): bool
  {
    return $this->ranges !== [];
  }

  /** @return list<string> the ranges opened by the operator, as CIDR */
  public function ranges(): array
  {
    return $this->ranges;
  }

  /**
   * The cleaned list from the organization's form: one entry per line, lowercase, without duplicates.
   *
   * @return list<string>
   */
  public static function parse(string $text): array
  {
    $entries = [];
    foreach (preg_split('/[\s,]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
      $entries[] = rtrim(trim($entry, '[]'), '.');
    }

    return array_values(array_unique($entries));
  }

  /**
   * The translation key of the problem of an entry, or null when it can be saved.
   *
   * @return array{0: string, 1: array<string, string>}|null
   */
  public function problem(string $entry): ?array
  {
    if (!$this->enabled()) {
      return ['network_exception.error.disabled', []];
    }
    $cidr = self::cidr($entry);
    if ($cidr === null) {
      return preg_match(self::HOST_NAME, $entry) === 1 && !str_contains($entry, '..') && filter_var($entry, FILTER_VALIDATE_IP) === false
        ? null
        : ['network_exception.error.format', ['entry' => $entry]];
    }
    if (self::overlapsBlocked($cidr)) {
      return ['network_exception.error.blocked', ['entry' => $entry]];
    }
    if (!$this->withinRanges($cidr)) {
      return ['network_exception.error.outside', ['entry' => $entry, 'ranges' => implode(', ', $this->ranges)]];
    }

    return null;
  }

  /**
   * What CaptureHttpClient lets through for these entries, checked again now (the
   * operator may have closed a range since): IPs and subnets within the ranges, and
   * the addresses of the host names that are.
   *
   * @param list<string>                     $entries
   * @param \Closure(string): list<string>   $resolve the addresses of a host name
   *
   * @return list<string>
   */
  public function allowList(array $entries, \Closure $resolve): array
  {
    if (!$this->enabled()) {
      return [];
    }
    $allowed = [];
    foreach (array_slice($entries, 0, self::MAX_ENTRIES) as $entry) {
      if (!is_string($entry) || $this->problem($entry) !== null) {
        continue;
      }
      $cidr = self::cidr($entry);
      if ($cidr !== null) {
        $allowed[] = $cidr;
        continue;
      }
      foreach ($resolve($entry) as $address) {
        $address = self::cidr($address);
        if ($address !== null && !self::overlapsBlocked($address) && $this->withinRanges($address)) {
          $allowed[] = $address;
        }
      }
    }

    return array_values(array_unique($allowed));
  }

  private function withinRanges(string $cidr): bool
  {
    foreach ($this->ranges as $range) {
      if (self::contains($range, $cidr)) {
        return true;
      }
    }

    return false;
  }

  private static function overlapsBlocked(string $cidr): bool
  {
    foreach (self::ALWAYS_BLOCKED as $blocked) {
      if (self::contains($blocked, $cidr) || self::contains($cidr, $blocked)) {
        return true;
      }
    }

    return false;
  }

  /** Whether the subnet $inner lies entirely within $outer. */
  private static function contains(string $outer, string $inner): bool
  {
    [$outerIp, $outerPrefix] = explode('/', $outer);
    [$innerIp, $innerPrefix] = explode('/', $inner);
    if (str_contains($outerIp, ':') !== str_contains($innerIp, ':')) {
      return false;
    }

    return (int) $innerPrefix >= (int) $outerPrefix && IpUtils::checkIp($innerIp, $outer);
  }

  /** An IP as /32 or /128, a subnet as it is, or null for anything else. */
  private static function cidr(string $entry): ?string
  {
    $entry = trim(strtolower($entry), '[]');
    [$ip, $prefix] = str_contains($entry, '/') ? explode('/', $entry, 2) : [$entry, null];
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
      return null;
    }
    $max = str_contains($ip, ':') ? 128 : 32;
    if ($prefix === null) {
      return $ip.'/'.$max;
    }
    if (!ctype_digit($prefix) || (int) $prefix > $max) {
      return null;
    }

    return $ip.'/'.(int) $prefix;
  }
}
