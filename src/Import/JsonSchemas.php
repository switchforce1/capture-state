<?php

declare(strict_types=1);

namespace App\Import;

use App\Check\JsonSchemaChecker;

/**
 * Turns the schema of an OpenAPI response into a JSON Schema (draft 2020-12)
 * that stands on its own: the component schemas it uses, followed from one to
 * the next, go into its $defs, and the OpenAPI 3.0 dialect becomes standard
 * (nullable, boolean exclusive bounds; discriminator, xml and the like dropped).
 * Any other reference becomes "true", which accepts anything.
 */
final class JsonSchemas
{
  private const string COMPONENTS = '#/components/schemas/';
  private const int MAX_DEFINITIONS = 500;
  /** Keywords holding values, not schemas: copied as they are. */
  private const array VALUES = ['enum', 'const', 'default', 'examples', 'required', 'type', 'format', 'pattern', 'title', 'description'];
  /** Keywords holding a map of schemas. */
  private const array MAPS = ['properties', 'patternProperties', 'dependentSchemas', '$defs', 'definitions'];
  /** OpenAPI keywords that JSON Schema does not have. */
  private const array DROPPED = ['nullable', 'discriminator', 'xml', 'externalDocs', 'example', 'readOnly', 'writeOnly', 'deprecated'];

  /** @var array<string, true> component schemas met and not converted yet */
  private array $queue = [];

  public function __construct(private readonly object $document)
  {
  }

  /** The schema as JSON text, or null when it cannot be used. */
  public function fromOpenApi(object|bool $schema): ?string
  {
    $this->queue = [];
    $root = $this->convert($schema);
    $definitions = [];
    while ($this->queue !== [] && count($definitions) < self::MAX_DEFINITIONS) {
      $name = (string) array_key_first($this->queue);
      unset($this->queue[$name]);
      if (array_key_exists($name, $definitions)) {
        continue;
      }
      $definitions[$name] = true;
      $target = Nodes::pointer($this->document, self::COMPONENTS.self::escape($name));
      $definitions[$name] = is_object($target) || is_bool($target) ? $this->convert($target) : true;
    }
    if (is_bool($root)) {
      $root = $root ? new \stdClass() : (object) ['not' => new \stdClass()];
    }
    $root = (object) ['$schema' => 'https://json-schema.org/draft/2020-12/schema', ...(array) $root];
    if ($definitions !== []) {
      $root->{'$defs'} = (object) $definitions;
    }

    try {
      $text = json_encode($root, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT);
    } catch (\JsonException) {
      return null;
    }

    return JsonSchemaChecker::problem($text) === null ? $text : null;
  }

  private function convert(mixed $node): mixed
  {
    if (is_array($node)) {
      return array_map($this->convert(...), $node);
    }
    if (!is_object($node)) {
      return $node;
    }
    $reference = $node->{'$ref'} ?? null;
    if (is_string($reference)) {
      // Siblings of $ref are ignored by OpenAPI 3.0.
      if (!str_starts_with($reference, self::COMPONENTS) || str_contains(substr($reference, strlen(self::COMPONENTS)), '/')) {
        return true;
      }
      $name = strtr(rawurldecode(substr($reference, strlen(self::COMPONENTS))), ['~1' => '/', '~0' => '~']);
      $this->queue[$name] = true;

      return (object) ['$ref' => '#/$defs/'.self::escape($name)];
    }

    $converted = new \stdClass();
    foreach (get_object_vars($node) as $key => $value) {
      $key = (string) $key;
      if (in_array($key, self::DROPPED, true) || str_starts_with($key, 'x-')) {
        continue;
      }
      if (($key === 'exclusiveMinimum' || $key === 'exclusiveMaximum') && is_bool($value)) {
        // OpenAPI 3.0: a flag on minimum or maximum.
        $bound = $key === 'exclusiveMinimum' ? 'minimum' : 'maximum';
        if ($value && is_numeric($node->{$bound} ?? null)) {
          $converted->{$key} = $node->{$bound};
        }
        continue;
      }
      if (($key === 'minimum' || $key === 'maximum') && ($node->{'exclusive'.ucfirst($key)} ?? null) === true) {
        continue;
      }
      $converted->{$key} = match (true) {
        in_array($key, self::VALUES, true) => $value,
        in_array($key, self::MAPS, true) && is_object($value) => (object) array_map($this->convert(...), get_object_vars($value)),
        default => $this->convert($value),
      };
    }

    if (($node->nullable ?? false) === true) {
      $type = $converted->type ?? null;
      if (is_string($type)) {
        $converted->type = [$type, 'null'];
      } elseif (is_array($type) && !in_array('null', $type, true)) {
        $converted->type = [...$type, 'null'];
      } elseif ($type === null) {
        return (object) ['anyOf' => [$converted, (object) ['type' => 'null']]];
      }
      if (isset($converted->enum) && is_array($converted->enum) && !in_array(null, $converted->enum, true)) {
        $converted->enum[] = null;
      }
    }

    return $converted;
  }

  /** A name as a JSON pointer segment. */
  private static function escape(string $name): string
  {
    return strtr($name, ['~' => '~0', '/' => '~1']);
  }
}
