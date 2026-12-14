<?php

declare(strict_types=1);

namespace Tests\Unit\Check;

use App\Check\CheckedCapture;
use App\Check\JavaScriptSandbox;
use Codeception\Scenario;
use Psr\Log\NullLogger;
use Tests\Support\UnitTester;

/**
 * Runs real code in the sandbox: needs Node.js and the npm dependencies, as in
 * the php and worker containers.
 */
final class JavaScriptSandboxCest
{
  private JavaScriptSandbox $sandbox;

  public function _before(UnitTester $I, Scenario $scenario): void
  {
    $projectDir = dirname(__DIR__, 3);
    if (!is_dir($projectDir.'/node_modules/quickjs-emscripten-core') || trim((string) shell_exec('command -v node')) === '') {
      $scenario->skip('Node.js and the npm dependencies are needed to run the sandbox.');
    }
    $this->sandbox = new JavaScriptSandbox($projectDir, new NullLogger());
  }

  public function passesOrFailsOnTheCapture(UnitTester $I): void
  {
    $capture = new CheckedCapture(201, ['content-type' => ['application/json']], ['items' => [['price' => 3], ['price' => 0]]]);

    $results = $this->sandbox->run([
      'assert(status === 201, "Code HTTP inattendu");',
      "assert(header('Content-Type').includes('json'));\nreturn headers['content-type'][0] === 'application/json';",
      'return content.items.every((item) => item.price > 0);',
      'assert(status === 200, "Code HTTP inattendu");',
      'throw new TypeError("cassé")',
      'return capture.content.items.length === 2;',
    ], $capture);

    $I->assertSame([
      ['passed' => true, 'reason' => null],
      ['passed' => true, 'reason' => null],
      ['passed' => false, 'reason' => 'error.check_js_returned_false'],
      ['passed' => false, 'reason' => 'Error: Code HTTP inattendu'],
      ['passed' => false, 'reason' => 'TypeError: cassé'],
      ['passed' => true, 'reason' => null],
    ], $results);
  }

  public function keepsTheCodeAwayFromTheServer(UnitTester $I): void
  {
    $results = $this->sandbox->run([
      'fetch("https://example.com")',
      'new XMLHttpRequest()',
      'require("fs")',
      'return typeof process === "undefined" && typeof std === "undefined" && typeof os === "undefined" && typeof setTimeout === "undefined";',
      'content.secret = 1',
      'return typeof globalThis.__captureJson === "undefined";',
    ], new CheckedCapture(200, [], ['a' => 1]));

    $I->assertSame([false, false, false, true, false, true], array_column($results, 'passed'));
    $I->assertStringContainsString('fetch', (string) $results[0]['reason']);
    $I->assertStringContainsString('not extensible', (string) $results[4]['reason'], 'The capture is frozen.');
  }

  public function stopsRunawayCode(UnitTester $I): void
  {
    $results = $this->sandbox->run([
      'while (true) {}',
      'const items = []; while (true) { items.push({ index: items.length }); }',
      'function deeper() { return deeper(); } deeper();',
      'return true;',
    ], new CheckedCapture(200, [], null));

    $I->assertSame(['passed' => false, 'reason' => 'error.check_js_timeout'], $results[0]);
    $I->assertFalse($results[1]['passed']);
    $I->assertStringContainsString('memory', (string) $results[1]['reason']);
    $I->assertFalse($results[2]['passed']);
    $I->assertSame(['passed' => true, 'reason' => null], $results[3], 'A rule that went wrong leaves the next ones alone.');
  }

  public function runsNodeWithoutWritesOrSubprocesses(UnitTester $I): void
  {
    $command = $this->sandbox->command();

    $I->assertContains('--permission', $command);
    $I->assertNotContains('--allow-child-process', $command);
    $I->assertSame([], array_filter($command, static fn (string $part): bool => str_starts_with($part, '--allow-fs-write')));
  }

  public function refusesTooLargeCaptures(UnitTester $I): void
  {
    $capture = new CheckedCapture(200, [], str_repeat('x', JavaScriptSandbox::MAX_CAPTURE_BYTES));

    $I->assertSame([['passed' => false, 'reason' => 'error.check_js_capture_too_large']], $this->sandbox->run(['return true;'], $capture));
    $I->assertSame([], $this->sandbox->run([], $capture));
  }
}
