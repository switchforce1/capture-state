<?php

declare(strict_types=1);

namespace Tests\Unit\Scenario;

use App\Scenario\SessionCookies;
use Tests\Support\UnitTester;

final class SessionCookiesCest
{
  public function sendsTheCookiesABrowserWouldSend(UnitTester $I): void
  {
    $now = new \DateTimeImmutable('2026-12-17 12:00:00');
    $cookie = static fn (string $name, string $domain, array $more = []): array => $more + ['name' => $name, 'value' => 'v-'.$name, 'domain' => $domain, 'path' => '/', 'expires' => -1, 'secure' => false];
    $session = ['cookies' => [
      $cookie('host', 'shop.test'),
      $cookie('domain', '.shop.test'),
      $cookie('other', 'other.test'),
      $cookie('secure', 'shop.test', ['secure' => true]),
      $cookie('account', 'shop.test', ['path' => '/account']),
      $cookie('expired', 'shop.test', ['expires' => $now->getTimestamp() - 1]),
      $cookie('later', 'shop.test', ['expires' => $now->getTimestamp() + 3600]),
    ], 'origins' => []];

    $I->assertSame('host=v-host; domain=v-domain; secure=v-secure; later=v-later', SessionCookies::header($session, 'https://shop.test/cart', $now));
    $I->assertSame('host=v-host; domain=v-domain; later=v-later', SessionCookies::header($session, 'http://shop.test/', $now), 'Secure cookies only over https.');
    $I->assertSame('host=v-host; domain=v-domain; secure=v-secure; account=v-account; later=v-later', SessionCookies::header($session, 'https://shop.test/account/orders', $now));
    $I->assertSame('host=v-host; domain=v-domain; secure=v-secure; later=v-later', SessionCookies::header($session, 'https://shop.test/accounting', $now), 'A path matches whole segments.');
    $I->assertSame('domain=v-domain', SessionCookies::header($session, 'https://api.shop.test/', $now), 'Only the domain cookie reaches a subdomain.');
    $I->assertNull(SessionCookies::header($session, 'https://evil-shop.test/', $now));
    $I->assertNull(SessionCookies::header(null, 'https://shop.test/', $now));
    $I->assertNull(SessionCookies::header(['cookies' => [], 'origins' => []], 'not a url', $now));
  }
}
