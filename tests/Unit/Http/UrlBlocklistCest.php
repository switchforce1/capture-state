<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\BlockedUrlException;
use App\Http\CaptureHttpClient;
use App\Http\UrlBlocklist;
use App\Translation\UserRuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\Process;
use Tests\Support\UnitTester;

final class UrlBlocklistCest
{
  /** Rule as typed, address, blocked or not. */
  private const array CASES = [
    ['domain', 'Example.com', 'https://example.com/', true],
    ['domain', 'example.com', 'http://API.example.com:8080/a?b=1', true],
    ['domain', '*.example.com', 'https://example.com./x', true],
    ['domain', 'https://example.com/a', 'https://example.com/b', true],
    ['domain', 'example.com', 'https://user:pass@example.com/', true],
    ['domain', 'example.com', 'https://example.com@other.test/', false],
    ['domain', 'example.com', 'https://notexample.com/', false],
    ['domain', 'example.com', 'https://example.com.evil.test/', false],
    ['domain', 'example.com', 'https://other.test/?u=example.com', false],
    ['domain', 'société.test', 'https://xn--socit-esab.test/', true],
    ['domain', '1.2.3.4', 'http://16909060/', true],
    ['domain', '1.2.3.4', 'http://0x1.2.3.4/', true],
    ['domain', '127.0.0.1', 'http://0177.1/', true],
    ['domain', '1.2.3.4', 'http://1.2.3.40/', false],
    ['url', 'https://example.com/private', 'http://example.com:80/Private/?page=2#top', true],
    ['url', 'example.com/private', 'https://example.com/%70rivate', true],
    ['url', 'example.com/private', 'https://example.com/a/../private', true],
    ['url', 'example.com/private', 'https://example.com/private/other', false],
    ['url', 'example.com/private', 'https://www.example.com/private', false],
    ['url', 'example.com/list?id=1', 'https://example.com/list?id=1', true],
    ['url', 'example.com/list?id=1', 'https://example.com/list?id=2', false],
    ['url', 'example.com:8443/', 'https://example.com:8443', true],
    ['url', 'example.com:8443/', 'https://example.com/', false],
    ['pattern', 'https://example.com/admin/*', 'http://example.com/admin/users?x=1', true],
    ['pattern', 'example.com/admin/*', 'https://example.com/public', false],
    ['pattern', '*.example.com', 'https://api.example.com/x', true],
    ['pattern', '*.example.com', 'https://example.com/x', false],
    ['pattern', '*/export/*.csv', 'https://any.test/v1/export/2026/all.csv', true],
    ['pattern', '*/export/*.csv', 'https://any.test/export/all.json', false],
    ['pattern', 'a.test/*b*b', 'https://a.test/b', false],
    ['pattern', 'a.test/*token=*', 'https://a.test/x?y=1&TOKEN=2', true],
    // A dot is a dot.
    ['pattern', 'a.test/*', 'https://aXtest/', false],
  ];

  public function comparesAddressesAlikeInPhpAndInTheBrowser(UnitTester $I): void
  {
    $cases = [];
    foreach (self::CASES as [$kind, $text, $url, $blocked]) {
      $rule = ['kind' => $kind, 'value' => UrlBlocklist::normalize($kind, $text)];
      $I->assertSame($blocked, UrlBlocklist::find([$rule], $url) !== null, "$kind $text / $url");
      $cases[] = ['rule' => $rule, 'url' => $url];
    }
    $node = new Process(['node', '--input-type=module', '-e', 'import { isBlocked } from "./sandbox/blocked-urls.mjs"; import { readFileSync } from "node:fs";
      console.log(JSON.stringify(JSON.parse(readFileSync(0, "utf8")).map(({ rule, url }) => isBlocked([rule], url))));'], codecept_root_dir());
    $node->setInput(json_encode($cases))->mustRun();
    foreach (json_decode($node->getOutput(), true) as $index => $blocked) {
      $I->assertSame(self::CASES[$index][3], $blocked, 'JavaScript: '.implode(' ', array_slice(self::CASES[$index], 0, 3)));
    }
  }

  public function refusesWhatIsNotARule(UnitTester $I): void
  {
    foreach ([
      ['regex', 'a.test'], ['domain', ''], ['domain', 'a b.test'], ['domain', 'exa$mple'], ['domain', 'a.*.test'],
      ['url', '/path'], ['url', 'a.test/*'], ['pattern', 'a.test'], ['pattern', '*'], ['pattern', '*/*'], ['url', 'a.test/'.str_repeat('x', 500)],
    ] as [$kind, $text]) {
      $I->expectThrowable(UserRuntimeException::class, static fn () => UrlBlocklist::normalize($kind, $text));
    }
  }

  public function refusesTheRequestAndItsRedirects(UnitTester $I): void
  {
    $requested = [];
    $client = new CaptureHttpClient(new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
      $requested[] = $url;

      return $url === 'https://open.test/go'
        ? new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://93.184.216.35/secret']])
        : new MockResponse('{"ok":true}');
    }), '', static fn (): array => ['93.184.216.34']);
    $options = ['extra' => [CaptureHttpClient::BLOCKED_URLS => [
      ['kind' => 'domain', 'value' => 'blocked.test'],
      ['kind' => 'domain', 'value' => '93.184.216.35'],
      ['kind' => 'pattern', 'value' => 'open.test/*id=7*'],
    ]]];
    $refused = function (string $url, array $more = []) use ($client, $options): bool {
      try {
        $client->request('GET', $url, $options + $more)->getContent();

        return false;
      } catch (\Throwable $error) {
        return BlockedUrlException::in($error) !== null;
      }
    };

    $I->assertTrue($refused('https://blocked.test/'));
    $I->assertTrue($refused('https://open.test/list', ['query' => ['id' => 7]]));
    $I->assertSame([], $requested);
    $I->assertTrue($refused('https://open.test/go'));
    $I->assertSame(['https://open.test/go'], $requested);
    $I->assertFalse($refused('https://open.test/list'));
  }
}
