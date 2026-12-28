<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Environment\EnvironmentResolver;
use App\Repository\UrlRuleRepository;
use App\Translation\UserRuntimeException;

/**
 * The addresses sources may not use (UrlRuleRepository): the application's for everyone, an organization's
 * for its collections, a group's for the collections shared with it. Checked when a source is saved or
 * imported, at each request and redirect of a capture (BlockedUrlHttpClient), and in the browser of the
 * journeys (sandbox/blocked-urls.mjs, the same rules in JavaScript: change both together).
 *
 * The scheme never counts, nor the case, the default port, the percent-encoding, or a final slash:
 * - domain: the host and all its subdomains;
 * - url: this address, whatever its query unless the rule has one;
 * - pattern: "*" stands for any text, on the host, path and query; without "/", it is about the host.
 */
final class UrlBlocklist
{
  public const string DOMAIN = 'domain';
  public const string URL = 'url';
  public const string PATTERN = 'pattern';
  public const array KINDS = [self::DOMAIN, self::URL, self::PATTERN];
  public const int MAX_LENGTH = 500;

  private const string HOST = '/^(?=.{1,253}$)(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?\.)*[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?$/';

  /** Without a repository, nothing is blocked. */
  public function __construct(
    private readonly ?UrlRuleRepository $rules = null,
    private readonly EnvironmentResolver $environments = new EnvironmentResolver(),
  ) {
  }

  /** @return list<array<string, mixed>> */
  public function rulesFor(?SourceGroup $group): array
  {
    return $this->rules?->applyingTo(
      $group?->getOrganization()?->getId(),
      array_map(static fn (Team $team): int => (int) $team->getId(), $group?->getTeams() ?? []),
    ) ?? [];
  }

  /**
   * The rule that forbids the address of a source, in its collection's default environment; null when none
   * does or when a variable is missing: its capture is checked anyway.
   *
   * @return array<string, mixed>|null
   */
  public function ruleAgainst(Source $source): ?array
  {
    $rules = $this->rulesFor($source->getSourceGroup());
    if ($rules === []) {
      return null;
    }
    try {
      $request = $this->environments->request($source);
    } catch (UserRuntimeException) {
      return self::find($rules, (string) $source->getUrl());
    }
    $query = json_decode((string) $request->query, true);

    return self::find($rules, self::withQuery($request->url, is_array($query) ? $query : []));
  }

  /**
   * @param list<array<string, mixed>> $rules
   *
   * @return array<string, mixed>|null
   */
  public static function find(array $rules, string $url): ?array
  {
    if ($rules === [] || null === $parts = self::split($url)) {
      return null;
    }
    foreach ($rules as $rule) {
      if (self::matches((string) $rule['kind'], (string) $rule['value'], $parts)) {
        return $rule;
      }
    }

    return null;
  }

  /**
   * What is saved for a rule typed by a user: the form its addresses are compared in.
   *
   * @throws UserRuntimeException when it is not a valid rule
   */
  public static function normalize(string $kind, string $text): string
  {
    $text = trim($text);
    $invalid = static fn (string $key): UserRuntimeException => new UserRuntimeException($key, ['value' => mb_substr($text, 0, 100)]);
    if (!in_array($kind, self::KINDS, true)) {
      throw $invalid('url_rule.error.kind');
    }
    if ($text === '' || mb_strlen($text) > self::MAX_LENGTH || preg_match('/\s/', $text) === 1) {
      throw $invalid('url_rule.error.value');
    }
    // "*.example.com" and "https://example.com/" are the domain too.
    $bare = (string) preg_replace('#^(?:https?|\*):/*#i', '', $text);
    if ($kind === self::PATTERN) {
      if (!str_contains($bare, '*')) {
        throw $invalid('url_rule.error.pattern_star');
      }
      [$host, $rest] = array_pad(explode('/', $bare, 2), 2, null);
      $host = str_contains($host, '*') ? mb_strtolower($host) : (self::split($host)['authority'] ?? mb_strtolower($host));
      if ($rest === null && !str_ends_with($host, '*')) {
        $rest = '*';
      }
      $pattern = (string) preg_replace('/\*+/', '*', $host.($rest === null ? '' : '/'.self::decode($rest)));
      // "*", "*/*" and the like would block everything.
      if (preg_match('/[\p{L}\p{N}]/u', $pattern) !== 1) {
        throw $invalid('url_rule.error.pattern_all');
      }

      return self::fitting($pattern, $invalid);
    }
    $parts = self::split($kind === self::DOMAIN ? (string) preg_replace('/^\*\./', '', $bare) : $bare);
    if ($parts === null || (preg_match(self::HOST, $parts['host']) !== 1 && filter_var($parts['host'], FILTER_VALIDATE_IP) === false)) {
      throw $invalid($kind === self::DOMAIN ? 'url_rule.error.domain' : 'url_rule.error.url');
    }
    if ($kind === self::DOMAIN) {
      return $parts['host'];
    }
    if (str_contains($bare, '*') || preg_match('#^[/\\\\?]#', $bare) === 1) {
      throw $invalid('url_rule.error.url');
    }

    return self::fitting($parts['authority'].$parts['path'].($parts['query'] === '' ? '' : '?'.$parts['query']), $invalid);
  }

  /** @param array<string, mixed> $rule */
  public static function refusal(array $rule, string $source): UserRuntimeException
  {
    return new UserRuntimeException('url_rule.error.blocked', self::parameters($rule) + ['name' => $source]);
  }

  /**
   * @param array<string, mixed> $rule
   *
   * @return array<string, string>
   */
  public static function parameters(array $rule): array
  {
    $reason = trim((string) ($rule['reason'] ?? ''));

    return [
      'rule' => (string) $rule['value'],
      'scope' => (string) ($rule['scope'] ?? 'application'),
      'by' => (string) ($rule['scope_name'] ?? ''),
      'reason' => $reason,
      'explained' => $reason === '' ? 'no' : 'yes',
    ];
  }

  /** @param array<mixed> $query */
  public static function withQuery(string $url, array $query): string
  {
    if ($query === []) {
      return $url;
    }
    $url = explode('#', $url, 2)[0];

    return $url.(str_contains($url, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986);
  }

  /** @param array{host: string, authority: string, path: string, query: string} $parts */
  private static function matches(string $kind, string $value, array $parts): bool
  {
    $path = $parts['authority'].$parts['path'];
    $full = $path.($parts['query'] === '' ? '' : '?'.$parts['query']);

    return match ($kind) {
      self::DOMAIN => $parts['host'] === $value || str_ends_with($parts['host'], '.'.$value),
      self::URL => str_contains($value, '?') ? $full === $value : rtrim($path, '/') === rtrim($value, '/'),
      self::PATTERN => self::glob($value, $full),
      default => false,
    };
  }

  /** "*" for any text, without a regular expression: its cost stays in proportion to the address. */
  private static function glob(string $pattern, string $text): bool
  {
    $pieces = explode('*', $pattern);
    $first = array_shift($pieces);
    if ($pieces === []) {
      return $first === $text;
    }
    $last = array_pop($pieces);
    if (strlen($text) < strlen($first) + strlen($last) || !str_starts_with($text, $first) || !str_ends_with($text, $last)) {
      return false;
    }
    $position = strlen($first);
    $end = strlen($text) - strlen($last);
    foreach ($pieces as $piece) {
      if ($piece === '') {
        continue;
      }
      $found = strpos($text, $piece, $position);
      if ($found === false || $found + strlen($piece) > $end) {
        return false;
      }
      $position = $found + strlen($piece);
    }

    return true;
  }

  /**
   * An address in the form rules are compared in, or null without a host. The scheme is optional.
   *
   * @return array{host: string, authority: string, path: string, query: string}|null
   */
  private static function split(string $url): ?array
  {
    $url = explode('#', trim($url), 2)[0];
    if (preg_match('#^(?:[a-z][a-z0-9+.\-]*:(?=[/\\\\]))?[/\\\\]*([^/\\\\?]*)([^?]*)(?:\?(.*))?$#is', $url, $match) !== 1) {
      return null;
    }
    $authority = (string) substr(strrchr('@'.$match[1], '@') ?: '', 1);
    if (preg_match('/^(\[[^\]]*\]|[^:]*)(?::(\d*))?$/', $authority, $address) !== 1) {
      return null;
    }
    $host = rtrim(mb_strtolower(mb_scrub(rawurldecode(trim($address[1], '[]')))), '.');
    if (preg_match('/^(?:0x[0-9a-f]*|\d+)(?:\.(?:0x[0-9a-f]*|\d+))*$/', $host) === 1) {
      $host = self::ipv4($host);
    } elseif (str_contains($host, ':')) {
      $host = (string) @inet_ntop((string) @inet_pton($host));
    } elseif (preg_match('/[^\x00-\x7f]/', $host) === 1) {
      $host = (string) idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
    }
    if ($host === '') {
      return null;
    }
    $port = $address[2] ?? '';

    return [
      'host' => $host,
      'authority' => $host.(in_array($port, ['', '80', '443'], true) ? '' : ':'.(int) $port),
      'path' => self::path(self::decode(str_replace('\\', '/', $match[2]))),
      'query' => self::decode($match[3] ?? ''),
    ];
  }

  /** Every way to write an IPv4 address that clients accept: 2130706433, 0x7f.1, 0177.0.0.1... */
  private static function ipv4(string $host): string
  {
    $numbers = [];
    foreach (explode('.', $host) as $part) {
      $number = match (true) {
        str_starts_with($part, '0x') => hexdec(substr($part, 2)),
        strlen($part) > 1 && $part[0] === '0' && strspn($part, '01234567') === strlen($part) => octdec($part),
        default => (float) $part,
      };
      if ($number > 0xFFFFFFFF) {
        return $host;
      }
      $numbers[] = (int) $number;
    }
    // The last number fills the bytes left.
    $last = array_pop($numbers);
    $count = count($numbers);
    if ($count > 3 || $last >= 256 ** (4 - $count) || array_filter($numbers, static fn (int $number): bool => $number > 255) !== []) {
      return $host;
    }
    foreach ($numbers as $index => $number) {
      $last += $number * 256 ** (3 - $index);
    }

    return (string) long2ip($last);
  }

  private static function decode(string $text): string
  {
    return mb_strtolower(mb_scrub(rawurldecode($text)));
  }

  /** Without "." and "..", as the client sends it. */
  private static function path(string $path): string
  {
    $kept = [];
    $segments = explode('/', ltrim($path, '/') === $path ? $path : substr($path, 1));
    foreach ($segments as $index => $segment) {
      if ($segment === '.' || $segment === '..') {
        if ($segment === '..') {
          array_pop($kept);
        }
        if ($index === count($segments) - 1) {
          $kept[] = '';
        }
        continue;
      }
      $kept[] = $segment;
    }

    return '/'.implode('/', $kept);
  }

  /** @param \Closure(string): UserRuntimeException $invalid */
  private static function fitting(string $value, \Closure $invalid): string
  {
    return mb_strlen($value) > self::MAX_LENGTH ? throw $invalid('url_rule.error.value') : $value;
  }
}
