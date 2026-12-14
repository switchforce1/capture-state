<?php

declare(strict_types=1);

namespace Tests\Unit\Check;

use App\Ai\AiComparison;
use App\Ai\AiContentVerifier;
use App\Ai\ScheduleConnectorResolver;
use App\Check\ContentChecker;
use App\Check\JavaScriptSandbox;
use App\Check\ScheduleChecker;
use App\Entity\CaptureSchedule;
use App\Entity\Snapshot;
use App\Entity\Source;
use Codeception\Scenario;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Translation\IdentityTranslator;
use Tests\Support\UnitTester;

final class ScheduleCheckerCest
{
  public function checksContentStatusHeadersAndCode(UnitTester $I, Scenario $scenario): void
  {
    $projectDir = dirname(__DIR__, 3);
    if (!is_dir($projectDir.'/node_modules/quickjs-emscripten-core') || trim((string) shell_exec('command -v node')) === '') {
      $scenario->skip('Node.js and the npm dependencies are needed to run the sandbox.');
    }
    // No AI rule: the connectors are never opened.
    $resolver = new \ReflectionClass(ScheduleConnectorResolver::class)->newInstanceWithoutConstructor();
    $checker = new ScheduleChecker(
      new ContentChecker(),
      new JavaScriptSandbox($projectDir, new NullLogger()),
      new AiContentVerifier(new AiComparison(new MockHttpClient())),
      $resolver,
      new IdentityTranslator(),
    );
    $schedule = new CaptureSchedule()->setChecks([
      ['kind' => 'path', 'target' => 'status', 'operator' => 'equals', 'value' => '200'],
      ['kind' => 'path', 'target' => 'header', 'path' => 'Content-Type', 'operator' => 'contains', 'value' => 'json'],
      ['kind' => 'js', 'value' => 'return content.total > 10;'],
      ['kind' => 'path', 'path' => 'total', 'operator' => 'gte', 'value' => '1'],
    ]);
    $snapshot = new Snapshot()
      ->setSource(new Source()->setLabel('Produits'))
      ->setData(['total' => 3])
      ->setStatusCode(200)
      ->setResponseHeaders(['content-type' => ['application/json']]);

    $results = $checker->check($schedule, [$snapshot]);

    $I->assertSame([true, true, false, true], array_column($results, 'passed'));
    $I->assertSame('Produits', $results[0]['source']);
    $I->assertSame('error.check_js_returned_false', $results[2]['reason']);
    $I->assertSame(1, $snapshot->getFailedChecks(), 'The results are also kept on the capture.');
    $I->assertArrayNotHasKey('source', $snapshot->getCheckResults()[0]);
  }
}
