<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use Codeception\Scenario;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\UnitTester;

/** The GitHub Action of ci/github-action: its definition, and its command line through its own node tests. */
final class GithubActionCest
{
  private const DIR = __DIR__.'/../../../ci/github-action';

  public function declaresItsInputsAndOutputs(UnitTester $I): void
  {
    $action = Yaml::parseFile(self::DIR.'/action.yml');

    $I->assertSame('node24', $action['runs']['using']);
    $I->assertFileExists(self::DIR.'/'.$action['runs']['main']);
    $I->assertSame(['url', 'token', 'schedule-id', 'fail-on', 'timeout', 'interval'], array_keys($action['inputs']));
    $I->assertSame(['run-id', 'status', 'outcome', 'url'], array_keys($action['outputs']));
    // The example workflow uses the action with its required inputs only from secrets.
    $example = Yaml::parseFile(self::DIR.'/example-workflow.yml');
    $step = $example['jobs']['capture-state']['steps'][0];
    $I->assertSame('switchforce1/capture-state/ci/github-action@main', $step['uses']);
    $I->assertSame('${{ secrets.CAPTURE_STATE_TOKEN }}', $step['with']['token']);
  }

  public function itsCommandLinePassesItsTests(UnitTester $I, Scenario $scenario): void
  {
    if (trim((string) shell_exec('command -v node')) === '') {
      $scenario->skip('Node.js is needed.');
    }
    $process = new Process(['node', '--test', '--test-reporter=tap', self::DIR.'/capture-state-run.test.mjs']);
    $process->run();

    $I->assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
    $I->assertStringContainsString('# pass 5', $process->getOutput());
  }
}
