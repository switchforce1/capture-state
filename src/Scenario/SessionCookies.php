<?php

declare(strict_types=1);

namespace App\Scenario;

/**
 * The cookies of a browser session (Playwright's storage state) that a request
 * to a URL would carry, as a Cookie header: the browser's rules on domain,
 * path, Secure and expiry. Used by the captures of a scenario with a shared session.
 */
final class SessionCookies
{
  /** @param array<string, mixed>|null $session */
  public static function header(?array $session, string $url, \DateTimeImmutable $now = new \DateTimeImmutable()): ?string
  {
    $parts = parse_url($url);
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($host === '' || !is_array($session['cookies'] ?? null)) {
      return null;
    }
    $secure = strtolower((string) ($parts['scheme'] ?? '')) === 'https';
    $path = (string) ($parts['path'] ?? '/') ?: '/';

    $pairs = [];
    foreach ($session['cookies'] as $cookie) {
      if (!is_array($cookie) || !is_string($cookie['name'] ?? null) || !is_scalar($cookie['value'] ?? null)) {
        continue;
      }
      $domain = strtolower((string) ($cookie['domain'] ?? ''));
      // ".example.com" was set for the domain and its subdomains, "example.com" for that host only.
      $matches = str_starts_with($domain, '.')
        ? $host === substr($domain, 1) || str_ends_with($host, $domain)
        : $host === $domain;
      $cookiePath = (string) ($cookie['path'] ?? '/') ?: '/';
      $inPath = $path === $cookiePath || str_starts_with($path, rtrim($cookiePath, '/').'/');
      $expires = (float) ($cookie['expires'] ?? -1);
      $alive = $expires < 0 || $expires > $now->getTimestamp();
      if ($matches && $inPath && $alive && ($secure || ($cookie['secure'] ?? false) !== true)) {
        $pairs[] = $cookie['name'].'='.$cookie['value'];
      }
    }

    return $pairs === [] ? null : implode('; ', $pairs);
  }
}
