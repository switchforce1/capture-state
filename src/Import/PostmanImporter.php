<?php

declare(strict_types=1);

namespace App\Import;

use App\Entity\SourceFolder;
use App\Entity\SourceType;

/**
 * Reads a Postman collection (format v2.1, v2.0 read alike), decoded with JSON
 * objects as objects: one source per request, its folders kept on three levels
 * at most. Postman's {{variables}} are written like ours: the collection's
 * variables become those of its environment. The authorization of a request,
 * else of its folders or of the collection, becomes a header or a query
 * parameter; a basic authorization that uses variables is left out.
 */
final class PostmanImporter
{
  /** @param object $document the decoded collection, see CollectionImporter::decode() */
  public function import(object $document, bool $unsafe): ImportedCollection
  {
    $info = Nodes::object($document, 'info');
    $description = Nodes::scalar($info, 'description') ?? Nodes::text(Nodes::object($info, 'description'), 'content');
    $collection = new ImportedCollection('postman', Nodes::text($info, 'name') ?? 'Postman', is_string($description) ? $description : null);
    foreach (Nodes::list($document, 'variable') as $variable) {
      $name = is_object($variable) ? Nodes::text($variable, 'key') : null;
      if ($name !== null && Variables::isValid($name) && Nodes::scalar($variable, 'disabled') !== true) {
        $collection->variables[$name] = (string) (Nodes::scalar($variable, 'value') ?? '');
      }
    }
    $this->items($collection, Nodes::list($document, 'item'), [], Nodes::object($document, 'auth'), $unsafe);

    return $collection;
  }

  /**
   * @param list<mixed>  $items
   * @param list<string> $folder
   */
  private function items(ImportedCollection $collection, array $items, array $folder, ?object $auth, bool $unsafe): void
  {
    foreach ($items as $item) {
      if (!is_object($item)) {
        continue;
      }
      $ownAuth = Nodes::object($item, 'auth') ?? $auth;
      if (property_exists($item, 'item')) {
        $name = Nodes::text($item, 'name');
        // Deeper folders go into the third level.
        $path = $name === null || count($folder) >= SourceFolder::MAX_DEPTH ? $folder : [...$folder, $name];
        $this->items($collection, Nodes::list($item, 'item'), $path, $ownAuth, $unsafe);
        continue;
      }
      $request = $item->request ?? null;
      if (is_string($request)) {
        $request = (object) ['url' => $request, 'method' => 'GET'];
      }
      if (!is_object($request)) {
        continue;
      }
      $method = strtoupper(Nodes::text($request, 'method') ?? 'GET');
      if (!$unsafe && !in_array(strtolower($method), CollectionImporter::SAFE_METHODS, true)) {
        ++$collection->skipped;
        continue;
      }
      $source = $this->source($collection, $request, Nodes::text($item, 'name') ?? $method, $method, $folder, Nodes::object($request, 'auth') ?? $ownAuth);
      if ($source !== null) {
        $collection->sources[] = $source;
      }
    }
  }

  /** @param list<string> $folder */
  private function source(ImportedCollection $collection, object $request, string $label, string $method, array $folder, ?object $auth): ?ImportedSource
  {
    $url = $this->url($collection, $request->url ?? null);
    if ($url === null) {
      ++$collection->skipped;

      return null;
    }
    $headers = [];
    $headerList = $request->header ?? [];
    foreach (is_array($headerList) ? $headerList : [] as $header) {
      $key = is_object($header) ? Nodes::text($header, 'key') : null;
      if ($key !== null && Nodes::scalar($header, 'disabled') !== true) {
        $headers[$key] = (string) (Nodes::scalar($header, 'value') ?? '');
      }
    }
    $query = [];
    $this->auth($auth, $headers, $query);
    $body = $this->body($request, $headers);
    $accept = '';
    foreach ($headers as $key => $value) {
      if (strtolower((string) $key) === 'accept') {
        $accept = strtolower($value);
      }
    }
    $type = match (true) {
      str_contains($accept, 'html') => SourceType::HTML_URL,
      str_contains($accept, 'xml') => SourceType::XML_URL,
      default => SourceType::JSON_URL,
    };

    return new ImportedSource($label, $method, $url, $type, $folder, $headers, $query, $body);
  }

  /** The raw URL, its path variables (:id) replaced by their value or a variable. */
  private function url(ImportedCollection $collection, mixed $url): ?string
  {
    $raw = is_string($url) ? $url : (is_object($url) ? Nodes::text($url, 'raw') : null);
    if ($raw === null && is_object($url)) {
      $host = Nodes::list($url, 'host');
      $path = Nodes::list($url, 'path');
      $protocol = Nodes::text($url, 'protocol') ?? 'https';
      $raw = $host === [] ? null : $protocol.'://'.implode('.', array_map('strval', $host)).($path === [] ? '' : '/'.implode('/', array_map(static fn (mixed $part): string => is_object($part) ? (string) Nodes::scalar($part, 'value') : (string) $part, $path)));
    }
    if ($raw === null || trim($raw) === '') {
      return null;
    }
    $raw = trim($raw);
    foreach (is_object($url) ? Nodes::list($url, 'variable') : [] as $variable) {
      $name = is_object($variable) ? Nodes::text($variable, 'key') : null;
      if ($name === null) {
        continue;
      }
      $value = (string) (Nodes::scalar($variable, 'value') ?? '');
      if ($value === '') {
        $value = '{{'.Variables::name($name).'}}';
        $collection->variables[Variables::name($name)] ??= '';
      }
      $raw = (string) preg_replace('~/:'.preg_quote($name, '~').'(?=[/?#]|$)~', '/'.addcslashes($value, '\\$'), $raw);
    }
    // "api.example.com/x" has no scheme: Postman sends it over HTTP(S).
    if (preg_match('~^(https?://|\{\{)~i', $raw) !== 1) {
      $raw = 'https://'.$raw;
    }

    return $raw;
  }

  /**
   * @param array<string, string> $headers
   * @param array<string, string> $query
   */
  private function auth(?object $auth, array &$headers, array &$query): void
  {
    $type = Nodes::text($auth, 'type');
    if ($type === null || $type === 'noauth' || $type === 'inherit') {
      return;
    }
    $values = self::authValues($auth, $type);
    if ($type === 'bearer' && isset($values['token'])) {
      $headers['Authorization'] = 'Bearer '.$values['token'];
    } elseif ($type === 'apikey' && isset($values['key'], $values['value'])) {
      if (($values['in'] ?? 'header') === 'query') {
        $query[$values['key']] = $values['value'];
      } else {
        $headers[$values['key']] = $values['value'];
      }
    } elseif ($type === 'basic' && !str_contains(($values['username'] ?? '').($values['password'] ?? ''), '{{')) {
      $headers['Authorization'] = 'Basic '.base64_encode(($values['username'] ?? '').':'.($values['password'] ?? ''));
    }
  }

  /**
   * The parameters of an authorization: a list of {key, value} in v2.1, an object in v2.0.
   *
   * @return array<string, string>
   */
  private static function authValues(object $auth, string $type): array
  {
    $parameters = $auth->{$type} ?? null;
    $values = [];
    if (is_array($parameters)) {
      foreach ($parameters as $parameter) {
        $key = is_object($parameter) ? Nodes::text($parameter, 'key') : null;
        if ($key !== null && is_scalar($parameter->value ?? null)) {
          $values[$key] = (string) $parameter->value;
        }
      }
    } elseif (is_object($parameters)) {
      foreach (get_object_vars($parameters) as $key => $value) {
        if (is_scalar($value)) {
          $values[(string) $key] = (string) $value;
        }
      }
    }

    return $values;
  }

  /**
   * The body of the request as text, with its content type when Postman sets one.
   *
   * @param array<string, string> $headers
   */
  private function body(object $request, array &$headers): ?string
  {
    $body = Nodes::object($request, 'body');
    if ($body === null || Nodes::scalar($body, 'disabled') === true) {
      return null;
    }
    $hasType = array_filter(array_keys($headers), static fn (string $key): bool => strtolower($key) === 'content-type') !== [];
    $type = static function (string $value) use (&$headers, $hasType): void {
      if (!$hasType) {
        $headers['Content-Type'] = $value;
      }
    };

    switch (Nodes::text($body, 'mode')) {
      case 'raw':
        $raw = Nodes::scalar($body, 'raw');
        $language = Nodes::text(Nodes::object(Nodes::object($body, 'options'), 'raw'), 'language');
        if ($language === 'json') {
          $type('application/json');
        } elseif ($language === 'xml') {
          $type('application/xml');
        }

        return is_string($raw) && $raw !== '' ? $raw : null;
      case 'urlencoded':
      case 'formdata':
        $fields = [];
        foreach (Nodes::list($body, (string) Nodes::text($body, 'mode')) as $field) {
          // Files cannot be sent: only text fields.
          if (is_object($field) && Nodes::text($field, 'key') !== null && Nodes::scalar($field, 'disabled') !== true && Nodes::text($field, 'type') !== 'file') {
            $fields[] = rawurlencode((string) Nodes::text($field, 'key')).'='.rawurlencode((string) (Nodes::scalar($field, 'value') ?? ''));
          }
        }
        $type('application/x-www-form-urlencoded');

        return $fields === [] ? null : implode('&', $fields);
      case 'graphql':
        $graphql = Nodes::object($body, 'graphql');
        $variables = Nodes::text($graphql, 'variables');
        $type('application/json');

        return json_encode([
          'query' => (string) Nodes::text($graphql, 'query'),
          'variables' => $variables === null ? null : (json_decode($variables) ?? $variables),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null;
      default:
        return null;
    }
  }
}
