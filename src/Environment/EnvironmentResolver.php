<?php

declare(strict_types=1);

namespace App\Environment;

use App\Entity\Environment;
use App\Entity\Source;
use App\Translation\UserRuntimeException;

/**
 * Substitutes the variables of an environment, written {{name}}, in the request of
 * a source: its URL, headers, cookies, query, body and options. The environment
 * chosen must be one of the source's collection; none chosen, the collection's
 * default one is used, and a collection without environments sends its sources
 * as they are. In the JSON fields, names and values are substituted once decoded,
 * so a value never breaks the JSON.
 */
final class EnvironmentResolver
{
  public const string PATTERN = '/\{\{\s*('.Environment::NAME_PATTERN.')\s*\}\}/';
  /** Secrets shorter than this are not masked: they would hide too much of the text. */
  private const int MIN_MASKED_LENGTH = 4;

  /** The environment chosen, else the default one of the source's collection, else none. */
  public function environmentFor(Source $source, ?Environment $chosen = null): ?Environment
  {
    return $chosen ?? $source->getSourceGroup()?->getDefaultEnvironment();
  }

  /**
   * @param array<string, string> $handed values handed on by the previous steps of a scenario,
   *                                    {{steps.<step>.<name>}}: masked like secrets, see mask()
   *
   * @throws UserRuntimeException for a variable the environment does not define, a value no
   *                              previous step handed on, or a variable used while no environment
   *                              applies: never sent as it is
   */
  public function request(Source $source, ?Environment $chosen = null, array $handed = []): SourceRequest
  {
    $environment = $this->environmentFor($source, $chosen);
    $values = $handed + ($environment?->values() ?? []);
    $label = (string) $source->getLabel();
    $text = fn (?string $value): ?string => $value === null ? $value : self::substitute($value, $values, $label, $environment);
    $json = function (?string $value) use ($values, $label, $environment): ?string {
      if ($value === null || trim($value) === '' || preg_match(self::PATTERN, $value) !== 1) {
        return $value;
      }
      try {
        // Objects stay objects, empty ones included.
        $decoded = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
      } catch (\JsonException) {
        // Reported as it is by the capture, like without variables; but never sent with one.
        foreach (self::variablesIn($value) as $variable) {
          if (!array_key_exists($variable, $values)) {
            self::substitute('{{'.$variable.'}}', $values, $label, $environment);
          }
        }

        return $value;
      }

      return json_encode(self::walk($decoded, $values, $label, $environment), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    };

    return new SourceRequest(
      (string) $text($source->getUrl()),
      $source->getMethod() ?? 'GET',
      $json($source->getHeaders()),
      $json($source->getCookies()),
      $json($source->getQuery()),
      $text($source->getBody()),
      $json($source->getOptions()),
      $environment,
      $handed,
    );
  }

  /**
   * @param array<string, string> $values
   *
   * @throws UserRuntimeException for an unknown variable
   */
  public static function substitute(string $text, array $values, string $source = '', ?Environment $environment = null): string
  {
    return (string) preg_replace_callback(self::PATTERN, static function (array $match) use ($values, $source, $environment): string {
      if (!array_key_exists($match[1], $values) && str_starts_with($match[1], 'steps.')) {
        // Outside a scenario, or after a step that did not hand it on.
        throw new UserRuntimeException('scenario.error.unknown_value', ['variable' => $match[1], 'name' => $source]);
      }
      if (!array_key_exists($match[1], $values) && $environment === null) {
        throw new UserRuntimeException('environment.error.no_environment', ['variable' => $match[1], 'name' => $source]);
      }
      if (!array_key_exists($match[1], $values)) {
        throw new UserRuntimeException('environment.error.unknown_variable', [
          'variable' => $match[1],
          'name' => $source,
          'environment' => (string) $environment?->getName(),
        ]);
      }

      return $values[$match[1]];
    }, $text);
  }

  /** @return list<string> the variables a text uses */
  public static function variablesIn(?string $text): array
  {
    preg_match_all(self::PATTERN, (string) $text, $matches);

    return array_values(array_unique($matches[1]));
  }

  /**
   * Replaces the secret values of these environments by {{name}}: for whatever
   * leaves the application towards an AI or a log, a captured page echoing a token included.
   * An array holds values by variable, such as those a scenario's steps hand on.
   *
   * @param Environment|array<string, string>|null ...$environments
   */
  public static function mask(string $text, Environment|array|null ...$environments): string
  {
    $secrets = [];
    foreach ($environments as $environment) {
      foreach ((is_array($environment) ? $environment : $environment?->getSecrets()) ?? [] as $name => $value) {
        if (mb_strlen($value) >= self::MIN_MASKED_LENGTH) {
          $secrets[$value] = '{{'.$name.'}}';
        }
      }
    }
    if ($secrets === []) {
      return $text;
    }
    // The longest first, so that a secret containing another is masked whole.
    uksort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

    return strtr($text, $secrets);
  }

  /** @param array<string, string> $values */
  private static function walk(mixed $value, array $values, string $label, ?Environment $environment): mixed
  {
    if (is_string($value)) {
      return self::substitute($value, $values, $label, $environment);
    }
    if (is_array($value)) {
      return array_map(static fn (mixed $item): mixed => self::walk($item, $values, $label, $environment), $value);
    }
    if (!$value instanceof \stdClass) {
      return $value;
    }
    $result = new \stdClass();
    foreach (get_object_vars($value) as $key => $item) {
      $result->{self::substitute((string) $key, $values, $label, $environment)} = self::walk($item, $values, $label, $environment);
    }

    return $result;
  }
}
