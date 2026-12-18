<?php

declare(strict_types=1);

namespace Tests\Unit\Journey;

use App\Entity\Source;
use App\Journey\JourneyRunner;
use App\Translation\UserRuntimeException;
use Psr\Log\NullLogger;
use Tests\Support\UnitTester;

final class JourneyRunnerCest
{
  public function startsAtTheSourceUrlWithItsQuery(UnitTester $I): void
  {
    $runner = new JourneyRunner('/app', new NullLogger());

    $I->assertSame('https://shop.test/', $runner->startUrl((new Source())->setUrl('https://shop.test/')));
    $I->assertSame(
      'https://shop.test/list?a=1&page=2&q=caf%C3%A9#top',
      $runner->startUrl((new Source())->setUrl('https://shop.test/list?a=1#top')->setQuery('{"page":2,"q":"café"}')),
    );
    foreach (['file:///etc/passwd', 'not a url', 'ftp://shop.test/'] as $url) {
      $I->expectThrowable(UserRuntimeException::class, static fn () => $runner->startUrl((new Source())->setUrl($url)));
    }
    $I->expectThrowable(UserRuntimeException::class, static fn () => $runner->startUrl((new Source())->setUrl('https://shop.test/')->setQuery('[1]')));
  }

  public function runsNodeWithItsPermissionModel(UnitTester $I): void
  {
    $command = (new JourneyRunner('/app', new NullLogger(), 'ws://browser:3000/', '/usr/bin/node'))->command();

    $I->assertSame(['/usr/bin/node', '--permission'], array_slice($command, 0, 2));
    $I->assertSame('/app/sandbox/journey-runner.mjs', end($command));
    $I->assertContains('--disallow-code-generation-from-strings', $command);
    $I->assertContains('--allow-fs-read=/app/node_modules/playwright-core/', $command);
    // Reads only: no write, child process, worker or addon.
    $I->assertSame([], array_values(array_filter($command, static fn (string $part): bool => str_starts_with($part, '--allow-') && !str_starts_with($part, '--allow-fs-read='))));
  }

  public function translatesTheRunnerCodes(UnitTester $I): void
  {
    $I->assertSame('journey.error.timeout', JourneyRunner::error('timeout'));
    $I->assertSame('journey.error.navigation_refused', JourneyRunner::error('navigation_refused'));
    $I->assertSame('journey.error.action_timeout', JourneyRunner::error('Timeout 10000ms exceeded.'));
    $I->assertSame('Le titre parle d’exemple', JourneyRunner::error('Le titre parle d’exemple'));
    $I->assertNull(JourneyRunner::error(''));
  }

  public function recognizesABrowserSession(UnitTester $I): void
  {
    $I->assertTrue(JourneyRunner::isSession(['cookies' => [], 'origins' => []]));
    $I->assertTrue(JourneyRunner::isSession(['cookies' => [['name' => 'id', 'value' => '1']], 'origins' => []]));
    foreach ([null, [], ['cookies' => []], ['cookies' => ['id' => 1], 'origins' => []], 'session'] as $invalid) {
      $I->assertFalse(JourneyRunner::isSession($invalid));
    }
  }
}
