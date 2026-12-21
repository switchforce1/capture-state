<?php

declare(strict_types=1);

namespace App\Import;

use App\Entity\SourceType;
use App\Translation\UserRuntimeException;

/**
 * Reads an OpenAPI 3 document (3.0 or 3.1), decoded with JSON objects as
 * objects, into a collection: one source per operation, in a folder named after
 * its first tag. The URL of each source is {{baseUrl}} followed by the path, its
 * path parameters {{variables}}; the required query and header parameters get
 * their example, or a variable when they have none. The security scheme of an
 * operation becomes a header or a query parameter holding a secret to fill in.
 * The schema of the successful response becomes the source's JSON Schema, see
 * JsonSchemas::fromOpenApi().
 */
final class OpenApiImporter
{
  private const array METHODS = ['get', 'head', 'post', 'put', 'patch', 'delete', 'options', 'trace'];

  /** @param object $document the decoded document, see CollectionImporter::decode() */
  public function import(object $document, bool $unsafe, ?string $baseUrl): ImportedCollection
  {
    $info = Nodes::object($document, 'info');
    $collection = new ImportedCollection(
      'openapi',
      Nodes::text($info, 'title') ?? 'OpenAPI',
      Nodes::text($info, 'description'),
    );
    $collection->variables['baseUrl'] = $this->baseUrl($document, $baseUrl);
    $schemas = new JsonSchemas($document);

    foreach ((array) (Nodes::object($document, 'paths') ?? []) as $path => $item) {
      if (!is_object($item) || !is_string($path)) {
        continue;
      }
      $item = Nodes::resolve($document, $item);
      $shared = Nodes::list($item, 'parameters');
      foreach (self::METHODS as $method) {
        $operation = Nodes::object($item, $method);
        if ($operation === null) {
          continue;
        }
        if (!$unsafe && !in_array($method, CollectionImporter::SAFE_METHODS, true)) {
          ++$collection->skipped;
          continue;
        }
        $collection->sources[] = $this->source($document, $collection, $schemas, $path, $method, $operation, $shared);
      }
    }

    return $collection;
  }

  /** The first server, its variables set to their default, or the URL typed in; a relative server goes after it. */
  private function baseUrl(object $document, ?string $typed): string
  {
    $typed = $typed === null ? '' : rtrim(trim($typed), '/');
    $server = Nodes::list($document, 'servers')[0] ?? null;
    $url = is_object($server) ? (Nodes::text($server, 'url') ?? '') : '';
    foreach ((array) (is_object($server) ? (Nodes::object($server, 'variables') ?? []) : []) as $name => $variable) {
      $default = is_object($variable) ? Nodes::scalar($variable, 'default') : null;
      $url = str_replace('{'.$name.'}', (string) $default, $url);
    }
    $url = rtrim($url, '/');
    if ($typed !== '') {
      return preg_match('~^https?://~i', $url) === 1 || $url === '' ? $typed : $typed.'/'.ltrim($url, '/');
    }
    if (preg_match('~^https?://~i', $url) !== 1) {
      throw new UserRuntimeException('import.error.base_url_required');
    }

    return $url;
  }

  /**
   * @param list<mixed> $shared parameters of the path, which the operation's own override
   */
  private function source(object $document, ImportedCollection $collection, JsonSchemas $schemas, string $path, string $method, object $operation, array $shared): ImportedSource
  {
    $headers = [];
    $query = [];
    $parameters = [];
    foreach ([...$shared, ...Nodes::list($operation, 'parameters')] as $parameter) {
      $parameter = is_object($parameter) ? Nodes::resolve($document, $parameter) : null;
      $name = $parameter === null ? null : Nodes::text($parameter, 'name');
      $in = $parameter === null ? null : Nodes::text($parameter, 'in');
      if ($name !== null && $in !== null) {
        $parameters[$in.' '.$name] = $parameter;
      }
    }

    $url = $path;
    foreach ($parameters as $parameter) {
      $name = (string) Nodes::text($parameter, 'name');
      $in = Nodes::text($parameter, 'in');
      if ($in === 'path') {
        // Identifiers change from one call to the next: always a variable.
        $variable = Variables::name($name);
        $collection->variables[$variable] ??= (string) $this->example($document, $parameter);
        $url = str_replace('{'.$name.'}', '{{'.$variable.'}}', $url);
        continue;
      }
      if (($in !== 'query' && $in !== 'header') || Nodes::scalar($parameter, 'required') !== true) {
        continue;
      }
      $value = $this->example($document, $parameter);
      if ($value === null) {
        $variable = Variables::name($name);
        $collection->variables[$variable] ??= '';
        $value = '{{'.$variable.'}}';
      }
      if ($in === 'query') {
        $query[$name] = $value;
      } elseif (!in_array(strtolower($name), ['accept', 'content-type', 'authorization'], true)) {
        $headers[$name] = $value;
      }
    }
    $this->security($document, $collection, $operation, $headers, $query);

    $body = null;
    if (!in_array($method, CollectionImporter::SAFE_METHODS, true)) {
      [$mediaType, $media] = self::media(Nodes::object(Nodes::resolve($document, Nodes::object($operation, 'requestBody') ?? new \stdClass()), 'content'));
      $example = $media === null ? null : $this->mediaExample($document, $media);
      if ($mediaType !== null && $example !== null) {
        $headers['Content-Type'] = $mediaType;
        $body = is_string($example) ? $example : json_encode($example, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT);
      }
    }

    [$type, $schema] = $this->response($document, $schemas, $operation);
    $tags = Nodes::list($operation, 'tags');
    $label = Nodes::text($operation, 'summary') ?? Nodes::text($operation, 'operationId') ?? strtoupper($method).' '.$path;

    return new ImportedSource(
      $label,
      strtoupper($method),
      '{{baseUrl}}'.$url,
      $type,
      is_string($tags[0] ?? null) ? [$tags[0]] : [],
      $headers,
      $query,
      $body === false ? null : $body,
      $schema,
    );
  }

  /**
   * The first security requirement of the operation, else of the document: a
   * bearer token or a key, as a secret of the environment.
   *
   * @param array<string, string> $headers
   * @param array<string, string> $query
   */
  private function security(object $document, ImportedCollection $collection, object $operation, array &$headers, array &$query): void
  {
    $requirements = property_exists($operation, 'security') ? Nodes::list($operation, 'security') : Nodes::list($document, 'security');
    $requirement = $requirements[0] ?? null;
    if (!is_object($requirement)) {
      return;
    }
    $schemes = Nodes::object(Nodes::object($document, 'components'), 'securitySchemes');
    foreach (array_keys((array) $requirement) as $name) {
      $scheme = Nodes::object($schemes, (string) $name);
      if ($scheme === null) {
        continue;
      }
      $scheme = Nodes::resolve($document, $scheme);
      $secret = Variables::name((string) $name);
      $type = Nodes::text($scheme, 'type');
      $httpScheme = strtolower((string) Nodes::text($scheme, 'scheme'));
      if ($type === 'apiKey') {
        $key = Nodes::text($scheme, 'name');
        if ($key === null || Nodes::text($scheme, 'in') === 'cookie') {
          continue;
        }
        if (Nodes::text($scheme, 'in') === 'query') {
          $query[$key] = '{{'.$secret.'}}';
        } else {
          $headers[$key] = '{{'.$secret.'}}';
        }
      } elseif ($type === 'http' && $httpScheme === 'basic') {
        $headers['Authorization'] = 'Basic {{'.$secret.'}}';
      } elseif (in_array($type, ['http', 'oauth2', 'openIdConnect'], true)) {
        $headers['Authorization'] = 'Bearer {{'.$secret.'}}';
      } else {
        continue;
      }
      $collection->secrets[$secret] ??= '';
    }
  }

  /**
   * The type of the successful response and the JSON Schema of its content.
   *
   * @return array{SourceType, ?string}
   */
  private function response(object $document, JsonSchemas $schemas, object $operation): array
  {
    $responses = (array) (Nodes::object($operation, 'responses') ?? []);
    $codes = array_map('strval', array_keys($responses));
    usort($codes, static fn (string $a, string $b): int => self::rank($a) <=> self::rank($b));
    foreach ($codes as $code) {
      if (self::rank($code) > 3 || !is_object($responses[$code])) {
        continue;
      }
      [$mediaType, $media] = self::media(Nodes::object(Nodes::resolve($document, $responses[$code]), 'content'));
      if ($mediaType === null) {
        continue;
      }
      $type = match (true) {
        str_contains($mediaType, 'json') => SourceType::JSON_URL,
        str_contains($mediaType, 'html') => SourceType::HTML_URL,
        str_contains($mediaType, 'xml') => SourceType::XML_URL,
        default => SourceType::JSON_URL,
      };
      $schema = $type === SourceType::JSON_URL && is_object($media) ? Nodes::object($media, 'schema') : null;

      return [$type, $schema === null ? null : $schemas->fromOpenApi($schema)];
    }

    return [SourceType::JSON_URL, null];
  }

  /** 200 first, then the other successes, then 2XX and default. */
  private static function rank(string $code): int
  {
    return match (true) {
      $code === '200' => 0,
      preg_match('/^2\d\d$/', $code) === 1 => 1,
      strtoupper($code) === '2XX' => 2,
      $code === 'default' => 3,
      default => 4,
    };
  }

  /**
   * The JSON media type of a content map if it has one, else its first.
   *
   * @return array{?string, ?object}
   */
  private static function media(?object $content): array
  {
    $types = (array) ($content ?? []);
    foreach ($types as $type => $media) {
      if (str_contains((string) $type, 'json') && is_object($media)) {
        return [(string) $type, $media];
      }
    }
    foreach ($types as $type => $media) {
      return [(string) $type, is_object($media) ? $media : null];
    }

    return [null, null];
  }

  /** The example of a parameter, as text, or null. */
  private function example(object $document, object $parameter): ?string
  {
    $value = $this->mediaExample($document, $parameter);
    if ($value === null) {
      return null;
    }

    if (is_bool($value)) {
      return $value ? 'true' : 'false';
    }

    return is_scalar($value) ? (string) $value : (json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null);
  }

  /** example, else the first of examples, else the schema's example, default or first enum value. */
  private function mediaExample(object $document, object $node): mixed
  {
    if (property_exists($node, 'example')) {
      return $node->example;
    }
    foreach ((array) (Nodes::object($node, 'examples') ?? []) as $example) {
      $example = is_object($example) ? Nodes::resolve($document, $example) : null;
      if ($example !== null && property_exists($example, 'value')) {
        return $example->value;
      }
    }
    $schema = Nodes::object($node, 'schema');
    $schema = $schema === null ? null : Nodes::resolve($document, $schema);
    if ($schema === null) {
      return null;
    }
    foreach (['example', 'default'] as $key) {
      if (property_exists($schema, $key)) {
        return $schema->{$key};
      }
    }
    $enum = Nodes::list($schema, 'enum');
    if ($enum !== []) {
      return $enum[0];
    }
    $examples = Nodes::list($schema, 'examples');

    return $examples[0] ?? null;
  }
}
