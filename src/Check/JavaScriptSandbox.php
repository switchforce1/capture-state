<?php

declare(strict_types=1);

namespace App\Check;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs the JavaScript verifications written by users, with sandbox/js-check-runner.mjs.
 *
 * The code runs in QuickJS compiled to WebAssembly, inside a Node process:
 * - QuickJS gives it no network, file system, process, timer or module loader,
 *   only the capture it checks (status, headers, content), frozen;
 * - each rule has its own runtime, with a memory limit, a stack limit and a deadline;
 * - Node runs with its permission model (reads limited to the runner and
 *   QuickJS, no writes, no child process, no worker, no native addon), without
 *   code generation from strings and with a small heap;
 * - the process gets an empty environment, so no secret of the application
 *   (database, AI keys, connector vault key) can be read, and a time limit.
 */
final class JavaScriptSandbox
{
  public const RULE_TIMEOUT_MS = 1000;
  public const RULE_MEMORY_BYTES = 32 * 1024 * 1024;
  /** Larger captures are not sent to the sandbox. */
  public const MAX_CAPTURE_BYTES = 2 * 1024 * 1024;
  private const RUNNER = 'sandbox/js-check-runner.mjs';
  /** Packages the runner loads, the only ones it may read. */
  private const PACKAGES = ['node_modules/quickjs-emscripten-core', 'node_modules/@jitl'];

  public function __construct(
    #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    private readonly LoggerInterface $logger,
    #[Autowire('%env(default::JS_SANDBOX_NODE)%')] private readonly ?string $node = null,
  ) {
  }

  /**
   * @param list<string> $rules code of each rule
   *
   * @return list<array{passed: bool, reason: ?string}> one result per rule, in order; reason is a translation key or the error of the code
   */
  public function run(array $rules, CheckedCapture $capture): array
  {
    if ($rules === []) {
      return [];
    }
    $failAll = static fn (string $reason): array => array_map(static fn (): array => ['passed' => false, 'reason' => $reason], $rules);

    try {
      $captureJson = json_encode($capture->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
      return $failAll('error.check_js_capture_unreadable');
    }
    if (strlen($captureJson) > self::MAX_CAPTURE_BYTES) {
      return $failAll('error.check_js_capture_too_large');
    }

    $input = sprintf(
      '{"capture":%s,"rules":%s,"timeoutMs":%d,"memoryBytes":%d}',
      $captureJson,
      json_encode(array_values($rules), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
      self::RULE_TIMEOUT_MS,
      self::RULE_MEMORY_BYTES,
    );

    $process = new Process($this->command(), $this->projectDir.'/sandbox', $this->emptyEnvironment(), $input, $this->timeout(count($rules)));
    try {
      $process->run();
    } catch (ProcessTimedOutException) {
      return $failAll('error.check_js_timeout');
    } catch (\Throwable $exception) {
      $this->logger->error('JavaScript sandbox could not start: {message}', ['message' => $exception->getMessage()]);

      return $failAll('error.check_js_unavailable');
    }

    $output = json_decode($process->getOutput(), true);
    if (!$process->isSuccessful() || !is_array($output) || !is_array($output['results'] ?? null) || count($output['results']) !== count($rules)) {
      $this->logger->error('JavaScript sandbox failed (exit {code}): {error}', [
        'code' => $process->getExitCode(),
        'error' => mb_substr($process->getErrorOutput(), 0, 500),
      ]);

      return $failAll('error.check_js_unavailable');
    }

    return array_map(static function (mixed $result): array {
      $passed = is_array($result) && ($result['passed'] ?? false) === true;
      $reason = is_array($result) && is_string($result['reason'] ?? null) ? mb_substr($result['reason'], 0, 300) : null;

      return [
        'passed' => $passed,
        'reason' => match ($reason) {
          'timeout' => 'error.check_js_timeout',
          'false' => 'error.check_js_returned_false',
          default => $passed ? null : $reason,
        },
      ];
    }, array_values($output['results']));
  }

  /** @return list<string> */
  public function command(): array
  {
    $command = [
      $this->node ?: 'node',
      '--permission',
      '--allow-fs-read='.$this->projectDir.'/'.self::RUNNER,
    ];
    foreach (self::PACKAGES as $package) {
      $command[] = '--allow-fs-read='.$this->projectDir.'/'.$package.'/';
    }
    array_push($command, '--disallow-code-generation-from-strings', '--max-old-space-size=128', $this->projectDir.'/'.self::RUNNER);

    return $command;
  }

  private function timeout(int $rules): float
  {
    return 5 + $rules * (self::RULE_TIMEOUT_MS / 1000 + 0.5);
  }

  /**
   * Every variable of the application removed, PATH aside so that node is found.
   *
   * @return array<string, string|false>
   */
  private function emptyEnvironment(): array
  {
    $names = array_keys(getenv() + $_ENV);
    foreach ($_SERVER as $name => $value) {
      if (is_string($value)) {
        $names[] = $name;
      }
    }
    $environment = array_fill_keys(array_map('strval', array_unique($names)), false);
    $environment['PATH'] = getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin';

    return $environment;
  }
}
