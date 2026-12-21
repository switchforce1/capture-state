<?php

declare(strict_types=1);

namespace App\Check;

use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\SchemaLoader;

/**
 * Checks a capture against a JSON Schema (draft 2020-12 by default, or the one
 * its $schema names): the rule "conforms to the JSON schema", see CheckRule.
 *
 * A schema is user input: the validator follows the standard only (no filters,
 * globals, pragmas or other extensions of the library) and resolves no
 * reference outside the schema itself, neither files nor URLs.
 */
final class JsonSchemaChecker
{
  public const int MAX_LENGTH = 100000;

  /**
   * The schema as the validator takes it.
   *
   * @throws \InvalidArgumentException with a translation key, when the text is not a usable schema
   */
  public static function parse(string $text): object|bool
  {
    if (mb_strlen($text) > self::MAX_LENGTH) {
      throw new \InvalidArgumentException('error.check_schema_too_long');
    }
    try {
      $schema = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
      throw new \InvalidArgumentException('error.check_schema_invalid_json');
    }
    if (!is_object($schema) && !is_bool($schema)) {
      throw new \InvalidArgumentException('error.check_schema_not_object');
    }
    try {
      // Loading parses the keywords, which reports a malformed schema.
      self::validator()->validate(null, $schema);
    } catch (SchemaException) {
      throw new \InvalidArgumentException('error.check_schema_unusable');
    }

    return $schema;
  }

  /** The translation key of the problem of a schema, or null when it can be used. */
  public static function problem(string $text): ?string
  {
    try {
      self::parse($text);

      return null;
    } catch (\InvalidArgumentException $exception) {
      return $exception->getMessage();
    }
  }

  /**
   * @param mixed $data the content, with JSON objects as objects, see data()
   *
   * @return array{passed: bool, actual: ?string} actual: the first error, "/path: message"
   *
   * @throws \InvalidArgumentException when the schema cannot be used
   */
  public function check(mixed $data, string $schema): array
  {
    try {
      $result = self::validator()->validate($data, self::parse($schema));
    } catch (SchemaException) {
      // A reference that does not resolve shows only now.
      throw new \InvalidArgumentException('error.check_schema_unusable');
    }
    $error = $result->error();

    return ['passed' => $error === null, 'actual' => $error === null ? null : self::describe($error)];
  }

  /**
   * The content as JSON Schema sees it: decoded from the raw response, so an
   * empty object stays an object, else converted from the parsed data.
   */
  public static function data(?string $raw, mixed $parsed): mixed
  {
    if ($raw !== null) {
      try {
        return json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
      } catch (\JsonException) {
        // HTML or XML: the tree of SourceContentNormalizer, as parsed.
      }
    }

    try {
      return json_decode(json_encode($parsed, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
      return null;
    }
  }

  private static function validator(): CompliantValidator
  {
    // No resolver: a $ref outside the schema fails instead of loading anything.
    return new CompliantValidator(new SchemaLoader(new SchemaParser(), null, true), 1, true);
  }

  /** The deepest error, where the content differs: "/items/0/id: The data (string) must match the type: integer". */
  private static function describe(ValidationError $error): string
  {
    while ($error->subErrors() !== []) {
      $error = $error->subErrors()[0];
    }
    $path = '/'.implode('/', array_map('strval', $error->data()->fullPath()));
    $text = $path.': '.(new ErrorFormatter())->formatErrorMessage($error);

    return mb_strlen($text) > 300 ? mb_substr($text, 0, 297).'…' : $text;
  }
}
