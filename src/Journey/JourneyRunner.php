<?php

declare(strict_types=1);

namespace App\Journey;

use App\Entity\Source;
use App\Environment\EnvironmentResolver;
use App\Environment\SourceRequest;
use App\Entity\WebJourney;
use App\Http\UrlBlocklist;
use App\Translation\UserRuntimeException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Runs one web journey with sandbox/journey-runner.mjs, in the Chromium of the
 * browser service, and relays its events as they come.
 *
 * Like App\Check\JavaScriptSandbox, the user's code runs in QuickJS compiled to
 * WebAssembly, which gives it only the `page` object of the runner; the Node
 * process runs with its permission model (reads limited to the runner, QuickJS
 * and playwright-core, no writes, no child process, no worker, no native addon),
 * without code generation from strings, with an empty environment and a time limit.
 * The browser runs in its own container, on a network shared with php and the
 * worker only. The source's cookies and headers go to the browser for the
 * source's origin; they never reach the user's code nor the AI.
 */
final class JourneyRunner
{
  public const SCRIPT_TIMEOUT_MS = 120_000;
  /** Longer: each step waits for the AI. */
  public const AGENT_TIMEOUT_MS = 300_000;
  public const ACTION_TIMEOUT_MS = 10_000;
  public const MEMORY_BYTES = 32 * 1024 * 1024;
  public const MAX_SCRIPT_STEPS = 60;
  /** The AI's actions, the first visit aside. */
  public const MAX_AGENT_STEPS = 25;
  /** Repairs by the AI in one test of a journey in JavaScript, see WebJourney::isSelfHeal(). */
  public const MAX_HEALS = 3;
  /** How often, at most, a running journey asks whether a user stopped it. */
  public const STOP_CHECK_SECONDS = 1.0;

  /** Codes of the runner, as translation keys. */
  public const ERRORS = [
    'timeout' => 'journey.error.timeout',
    'browser_unavailable' => 'journey.error.browser_unavailable',
    'too_many_steps' => 'journey.error.too_many_steps',
    'navigation_refused' => 'journey.error.navigation_refused',
    'url_blocked' => 'journey.error.url_blocked',
  ];

  private const RUNNER = 'sandbox/journey-runner.mjs';
  private const BLOCKED_URLS = 'sandbox/blocked-urls.mjs';
  /** Packages the runner loads, the only ones it may read. */
  private const PACKAGES = ['node_modules/quickjs-emscripten-core', 'node_modules/@jitl', 'node_modules/playwright-core'];
  /** Read by playwright-core when it loads, to detect WSL; absent from the container. */
  private const SYSTEM_READS = ['/proc/sys/fs/binfmt_misc/WSLInterop', '/run/WSL'];

  public function __construct(
    #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    private readonly LoggerInterface $logger,
    #[Autowire('%env(JOURNEY_BROWSER_URL)%')] private readonly string $browserUrl = 'ws://browser:3000/',
    #[Autowire('%env(default::JS_SANDBOX_NODE)%')] private readonly ?string $node = null,
    private readonly EnvironmentResolver $environments = new EnvironmentResolver(),
    private readonly UrlBlocklist $blocklist = new UrlBlocklist(),
  ) {
  }

  /**
   * @param callable(array<string, mixed>): void $onStep called with each step, its screenshot base64-encoded
   * @param (callable(array<string, mixed>): array<string, mixed>)|null $decide in AI mode, the next action for a page;
   *                                                                     ['action' => 'end'] stops the journey; in
   *                                                                     JavaScript with self-repair, the element to use
   *                                                                     when the page has `heal`, or 'end'
   *
   * @param array{cookies: list<array<string, mixed>>, origins: list<array<string, mixed>>}|array{}|null $session
   *        in a scenario with a shared session, what the previous journey left (empty before the first one): the
   *        journey starts with it and returns its own; null for a journey on its own
   *
   * @param (callable(): bool)|null $shouldStop whether a user asked to stop the journey: the runner is then closed,
   *                                     with the browser page, and 'stopped' returned
   *
   * @param array<string, string> $handed in a scenario, the values the previous steps handed on, by variable:
   *                                      usable like the environment's and masked like its secrets
   * @param list<array{name: string, from: string, path: ?string}> $extractions in a scenario, what the runner
   *                                      reads on the last page, returned in 'values' with what keep() handed on
   *
   * @return array{status: string, error: ?string, session?: ?array<string, mixed>, values?: array<string, string>} passed,
   *         failed, error or stopped; the error is a translation key or the journey's error; the session when one was
   *         given; the values read, by name, when the journey ended
   *
   * @throws UserRuntimeException when the source cannot be opened
   */
  public function run(WebJourney $journey, callable $onStep, ?callable $decide = null, ?array $session = null, ?callable $shouldStop = null, array $handed = [], array $extractions = []): array
  {
    $source = $journey->getSource() ?? throw new UserRuntimeException('journey.error.source_required');
    // In the default environment of the source's collection: its variables in the URL, cookies and headers,
    // and in the values the journey types ({{name}}), substituted by the runner.
    $request = $this->environments->request($source, null, $handed);
    $startUrl = $this->startUrl($source, $request);
    $rules = $this->blocklist->rulesFor($source->getSourceGroup());
    if (null !== $rule = UrlBlocklist::find($rules, $startUrl)) {
      throw UrlBlocklist::refusal($rule, (string) $source->getLabel());
    }
    $agent = $journey->isAi();
    $timeoutMs = $agent ? self::AGENT_TIMEOUT_MS : self::SCRIPT_TIMEOUT_MS;
    $config = [
      'mode' => $agent ? 'agent' : 'script',
      'browserUrl' => $this->browserUrl,
      'startUrl' => $startUrl,
      // What the page may not open nor load, redirects included.
      'blockedUrls' => array_map(static fn (array $rule): array => ['kind' => $rule['kind'], 'value' => $rule['value']], $rules),
      'script' => $agent ? '' : (string) $journey->getScript(),
      'cookies' => (object) $this->decodeObject($request->cookies, 'cookies'),
      'headers' => (object) $this->headers($request),
      // Only through stdin: the runner masks the secrets in all it sends back.
      'variables' => (object) ($handed + ($request->environment?->values() ?? [])),
      // The values handed on are masked too: they are never recorded.
      'secrets' => array_values(array_merge($request->environment?->getSecrets() ?? [], $handed)),
      'extract' => array_map(static fn (array $extraction): array => [
        'name' => $extraction['name'],
        'from' => $extraction['from'],
        'path' => $extraction['path'],
      ], $extractions),
      'timeoutMs' => $timeoutMs,
      'actionTimeoutMs' => self::ACTION_TIMEOUT_MS,
      'memoryBytes' => self::MEMORY_BYTES,
      // The first visit and the verdict count too.
      'maxSteps' => $agent ? self::MAX_AGENT_STEPS + 2 : self::MAX_SCRIPT_STEPS,
      // A failed action on an element asks $decide for another one, see the runner.
      'heal' => !$agent && $journey->isSelfHeal() && $decide !== null ? self::MAX_HEALS : 0,
      // Only through stdin, like the source's cookies: never in the command line nor the environment.
      'storageState' => self::isSession($session) ? $session : null,
      'exportStorage' => $session !== null,
    ];

    $input = new InputStream();
    $process = new Process($this->command(), $this->projectDir.'/sandbox', $this->emptyEnvironment(), $input, $timeoutMs / 1000 + 20);
    $end = null;
    $stopped = false;
    $checkedAt = 0.0;
    // Asked at most every STOP_CHECK_SECONDS while the runner works, and always before the AI is.
    $stopRequested = static function (bool $now = false) use ($shouldStop, &$checkedAt): bool {
      if ($shouldStop === null || (!$now && microtime(true) - $checkedAt < self::STOP_CHECK_SECONDS)) {
        return false;
      }
      $checkedAt = microtime(true);

      return $shouldStop();
    };
    try {
      $process->start();
      $input->write(json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n");
      $buffer = '';
      // Without blocking, so that a stop is seen while the page or the user's code is busy.
      foreach ($process->getIterator(Process::ITER_SKIP_ERR | Process::ITER_NON_BLOCKING) as $chunk) {
        if ($stopRequested()) {
          $stopped = true;
          break;
        }
        if ($chunk === '') {
          usleep(50_000);
          continue;
        }
        $buffer .= $chunk;
        while (($position = strpos($buffer, "\n")) !== false) {
          $line = substr($buffer, 0, $position);
          $buffer = substr($buffer, $position + 1);
          $event = json_decode($line, true);
          if (!is_array($event)) {
            continue;
          }
          $type = $event['type'] ?? null;
          if ($type === 'step') {
            $onStep($event);
          } elseif ($type === 'observe') {
            if ($stopRequested(true)) {
              $stopped = true;
              break 2;
            }
            $input->write(json_encode(
              $decide === null ? ['action' => 'end'] : $decide($event),
              JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            )."\n");
          } elseif ($type === 'end') {
            $end = $event;
          }
        }
      }
      if ($stopped) {
        // Closing the runner drops its connection, and the browser service closes the page with it.
        $input->close();
        $process->stop(2);

        return ['status' => 'stopped', 'error' => null];
      }
      $input->close();
      $process->wait();
    } catch (ProcessTimedOutException) {
      return ['status' => 'error', 'error' => 'journey.error.timeout'];
    } catch (\Throwable $exception) {
      if ($process->isRunning()) {
        $process->stop(1);
      }
      if ($exception instanceof UserRuntimeException) {
        throw $exception;
      }
      $this->logger->error('Web journey runner failed: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);

      return ['status' => 'error', 'error' => 'journey.error.runner_unavailable'];
    }

    if (!is_array($end)) {
      $this->logger->error('Web journey runner ended without a result (exit {code}): {error}', [
        'code' => $process->getExitCode(),
        'error' => mb_substr($process->getErrorOutput(), 0, 500),
      ]);

      return ['status' => 'error', 'error' => 'journey.error.runner_unavailable'];
    }

    $status = in_array($end['status'] ?? null, ['passed', 'failed', 'error'], true) ? $end['status'] : 'error';
    $result = ['status' => $status, 'error' => self::error(is_string($end['error'] ?? null) ? $end['error'] : null)];
    if (is_array($end['values'] ?? null)) {
      $result['values'] = array_filter($end['values'], static fn (mixed $value, mixed $name): bool => is_string($name) && is_scalar($value), ARRAY_FILTER_USE_BOTH);
    }
    if ($session !== null) {
      // Lost with a timeout or a crash: the next step starts with the session it had.
      $result['session'] = self::isSession($end['storage'] ?? null) ? $end['storage'] : $session;
    }

    return $result;
  }

  /** A browser session as Playwright gives it: its cookies and the local storage of each origin. */
  public static function isSession(mixed $session): bool
  {
    return is_array($session) && is_array($session['cookies'] ?? null) && array_is_list($session['cookies'])
      && is_array($session['origins'] ?? null) && array_is_list($session['origins']);
  }

  /** A code of the runner as its translation key, any other error as it is. */
  public static function error(?string $error): ?string
  {
    if ($error === null || $error === '') {
      return null;
    }

    if (isset(self::ERRORS[$error])) {
      return self::ERRORS[$error];
    }

    // Playwright's message when an element never shows up.
    return preg_match('/^Timeout \d+ms exceeded\.?$/', $error) === 1 ? 'journey.error.action_timeout' : mb_substr($error, 0, 500);
  }

  /** @return list<string> */
  public function command(): array
  {
    $command = [
      $this->node ?: 'node',
      '--permission',
      '--allow-fs-read='.$this->projectDir.'/'.self::RUNNER,
      '--allow-fs-read='.$this->projectDir.'/'.self::BLOCKED_URLS,
    ];
    foreach (self::PACKAGES as $package) {
      $command[] = '--allow-fs-read='.$this->projectDir.'/'.$package.'/';
    }
    foreach (self::SYSTEM_READS as $path) {
      $command[] = '--allow-fs-read='.$path;
    }
    array_push($command, '--disallow-code-generation-from-strings', '--max-old-space-size=256', $this->projectDir.'/'.self::RUNNER);

    return $command;
  }

  /** The source's URL with its query parameters, its environment's variables substituted. */
  public function startUrl(Source $source, ?SourceRequest $request = null): string
  {
    $request ??= $this->environments->request($source);
    $url = $request->url;
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
      throw new UserRuntimeException('error.invalid_url', ['name' => (string) $source->getLabel(), 'url' => (string) $source->getUrl()]);
    }
    $query = $this->decodeObject($request->query, 'query');
    if ($query === []) {
      return $url;
    }
    [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);

    return $base.(str_contains($base, '?') ? '&' : '?').http_build_query($query).($fragment === null ? '' : '#'.$fragment);
  }

  /** @return array<string, string> */
  private function headers(SourceRequest $request): array
  {
    $headers = [];
    foreach ($this->decodeObject($request->headers, 'headers') as $name => $value) {
      if (is_scalar($value)) {
        $headers[(string) $name] = (string) $value;
      }
    }

    return $headers;
  }

  /** @return array<string, mixed> */
  private function decodeObject(?string $value, string $field): array
  {
    if ($value === null || trim($value) === '') {
      return [];
    }
    try {
      $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    } catch (\JsonException $exception) {
      throw new UserRuntimeException('error.option_invalid_json', ['field' => $field], $exception);
    }
    if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
      throw new UserRuntimeException('error.option_not_object', ['field' => $field]);
    }

    return $decoded;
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
