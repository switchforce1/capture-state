<?php

declare(strict_types=1);

namespace Tests\Unit\Journey;

use App\Entity\Source;
use App\Entity\WebJourney;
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

  /** A stop asked while the runner is busy closes it without waiting for its end, the steps already given kept. */
  public function stopsWhenAUserAsks(UnitTester $I): void
  {
    $project = sys_get_temp_dir().'/journey-runner-'.bin2hex(random_bytes(4));
    mkdir($project.'/sandbox', 0o700, true);
    // Stands for node: one step, then a page that never ends.
    file_put_contents($project.'/node', "#!/bin/sh\necho '{\"type\":\"step\",\"index\":1,\"action\":\"goto\",\"passed\":true}'\nexec sleep 30\n");
    chmod($project.'/node', 0o700);
    $journey = (new WebJourney())->setScript('await page.goto("/");')->setSource((new Source())->setTypeCode('WEB_PAGE')->setUrl('https://shop.test/'));

    try {
      $steps = [];
      $asked = 0;
      $started = microtime(true);
      $result = (new JourneyRunner($project, new NullLogger(), 'ws://browser:3000/', $project.'/node'))->run(
        $journey,
        static function (array $step) use (&$steps): void { $steps[] = $step['index']; },
        shouldStop: static function () use (&$asked, &$steps): bool { ++$asked; return $steps !== []; },
      );

      $I->assertSame(['status' => 'stopped', 'error' => null], $result);
      $I->assertSame([1], $steps);
      $I->assertGreaterThan(0, $asked);
      $I->assertLessThan(10, microtime(true) - $started);
    } finally {
      unlink($project.'/node');
      rmdir($project.'/sandbox');
      rmdir($project);
    }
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
