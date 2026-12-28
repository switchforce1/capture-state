<?php

declare(strict_types=1);

namespace App\Import;

use App\Check\JsonSchemaChecker;
use App\Entity\Environment;
use App\Entity\Organization;
use App\Entity\Source;
use App\Entity\SourceFolder;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Http\UrlBlocklist;
use App\Translation\UserRuntimeException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Creates a collection of sources from an OpenAPI 3 document (JSON or YAML) or
 * a Postman collection v2.1 (JSON): the collection belongs to the user who
 * imports it, its folders and sources follow the file, and its variables (the
 * base URL, path parameters, tokens to fill in) go into a new environment, its
 * default one. Only GET and HEAD requests are imported unless the others are
 * asked for: a collection capture sends every request it holds.
 * Errors are UserRuntimeException with a key under import.error.*.
 */
final class CollectionImporter
{
  public const array SAFE_METHODS = ['get', 'head'];
  public const int MAX_BYTES = 2_000_000;
  public const int MAX_SOURCES = 300;
  /** Values of a decoded file: beyond, the file is refused (YAML aliases can multiply them). */
  private const int MAX_NODES = 200_000;
  private const int MAX_URL_LENGTH = 255;

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly OpenApiImporter $openApi = new OpenApiImporter(),
    private readonly PostmanImporter $postman = new PostmanImporter(),
    private readonly UrlBlocklist $blocklist = new UrlBlocklist(),
  ) {
  }

  /** Reads a file without saving anything. */
  public function read(string $content, bool $unsafe = false, ?string $baseUrl = null): ImportedCollection
  {
    $document = self::decode($content);
    if (is_string($document->openapi ?? null) && str_starts_with($document->openapi, '3.')) {
      return $this->openApi->import($document, $unsafe, $baseUrl);
    }
    if (property_exists($document, 'swagger') || property_exists($document, 'openapi')) {
      throw new UserRuntimeException('import.error.openapi_version');
    }
    $info = Nodes::object($document, 'info');
    if (str_contains((string) Nodes::text($info, 'schema'), 'getpostman.com') || Nodes::text($info, '_postman_id') !== null) {
      return $this->postman->import($document, $unsafe);
    }

    throw new UserRuntimeException('import.error.unknown_format');
  }

  /** Saves what read() found as a new collection of the user, named $name when given. */
  public function create(ImportedCollection $imported, User $user, ?string $name = null, ?Organization $organization = null): SourceGroup
  {
    if ($imported->sources === []) {
      throw new UserRuntimeException('import.error.empty');
    }
    $name = self::shorten(trim((string) $name) !== '' ? trim((string) $name) : $imported->name, 255);

    return $this->entityManager->wrapInTransaction(function () use ($imported, $user, $name, $organization): SourceGroup {
      $group = new SourceGroup();
      $group->setName($name);
      // The description is HTML: the file's text is escaped, its line breaks kept.
      $group->setDescription($imported->description === null ? null : '<p>'.nl2br(htmlspecialchars(self::shorten($imported->description, 5000), ENT_QUOTES | ENT_HTML5, 'UTF-8')).'</p>');
      $group->setOwner($user);
      $group->shareWith($organization);
      $this->entityManager->persist($group);

      $environment = $this->environment($imported, $user, $name);
      if ($environment !== null) {
        $this->entityManager->persist($environment);
        $group->setDefaultEnvironment($environment);
      }

      $folders = [];
      $count = 0;
      foreach ($imported->sources as $item) {
        if ($count >= self::MAX_SOURCES || mb_strlen($item->url) > self::MAX_URL_LENGTH) {
          ++$imported->skipped;
          continue;
        }
        $source = (new Source())
          ->setLabel(self::shorten($item->label, 255))
          ->setTypeCode($item->type->value)
          ->setUrl($item->url)
          ->setMethod(substr($item->method, 0, 10))
          ->setHeaders($item->headers === [] ? null : json_encode($item->headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
          ->setQuery($item->query === [] ? null : json_encode($item->query, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
          ->setBody($item->body)
          ->setResponseSchema($item->responseSchema !== null && JsonSchemaChecker::problem($item->responseSchema) === null ? $item->responseSchema : null);
        $group->addSource($source);
        if ($this->blocklist->ruleAgainst($source) !== null) {
          $group->removeSource($source);
          ++$imported->skipped;
          continue;
        }
        $source->setFolder($this->folder($group, $folders, $item->folder));
        $this->entityManager->persist($source);
        ++$count;
      }
      $this->entityManager->flush();

      return $group;
    });
  }

  /**
   * The file decoded, JSON objects and YAML maps as objects.
   *
   * @throws UserRuntimeException when it is too large, unreadable or not an object
   */
  public static function decode(string $content): object
  {
    if (strlen($content) > self::MAX_BYTES) {
      throw new UserRuntimeException('import.error.too_large', ['max' => self::MAX_BYTES / 1_000_000]);
    }
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
    try {
      $document = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
      try {
        $document = Yaml::parse($content, Yaml::PARSE_OBJECT_FOR_MAP);
      } catch (ParseException) {
        throw new UserRuntimeException('import.error.unreadable');
      }
    }
    if (!is_object($document)) {
      throw new UserRuntimeException('import.error.unreadable');
    }
    self::checkSize($document);

    return $document;
  }

  /** Counts the values, shared ones as often as they are used. */
  private static function checkSize(object $document): void
  {
    $stack = [$document];
    $count = 0;
    while ($stack !== []) {
      $node = (array) array_pop($stack);
      $count += 1 + count($node);
      if ($count > self::MAX_NODES) {
        throw new UserRuntimeException('import.error.too_large', ['max' => self::MAX_BYTES / 1_000_000]);
      }
      foreach ($node as $child) {
        if (is_object($child) || is_array($child)) {
          $stack[] = $child;
        }
      }
    }
  }

  /** The variables and secrets of the file, as many as an environment holds, or null when there are none. */
  private function environment(ImportedCollection $imported, User $user, string $name): ?Environment
  {
    $secrets = [];
    $variables = [];
    $room = Environment::MAX_VARIABLES;
    foreach ($imported->secrets as $key => $value) {
      if ($room > 0 && Variables::isValid((string) $key)) {
        $secrets[(string) $key] = self::shorten($value, Environment::MAX_VALUE_LENGTH);
        --$room;
      }
    }
    foreach ($imported->variables as $key => $value) {
      if ($room > 0 && Variables::isValid((string) $key) && !isset($secrets[(string) $key])) {
        $variables[(string) $key] = self::shorten($value, Environment::MAX_VALUE_LENGTH);
        --$room;
      }
    }
    if ($variables === [] && $secrets === []) {
      return null;
    }

    return (new Environment())
      ->setName(self::shorten($name, 50))
      ->setOwner($user)
      ->setVariables($variables)
      ->setSecrets($secrets);
  }

  /**
   * The folder at this path, created with its parents as needed; once the
   * collection holds as many folders as it may, the deepest one there is.
   *
   * @param array<string, SourceFolder> $folders created ones, by path
   * @param list<string>                $path
   */
  private function folder(SourceGroup $group, array &$folders, array $path): ?SourceFolder
  {
    $parent = null;
    $key = '';
    foreach (array_slice($path, 0, SourceFolder::MAX_DEPTH) as $name) {
      $name = self::shorten(trim(str_replace('/', '-', preg_replace('/\s+/u', ' ', $name) ?? '')), SourceFolder::MAX_NAME_LENGTH);
      if ($name === '') {
        continue;
      }
      $key .= '/'.mb_strtolower($name);
      if (!isset($folders[$key])) {
        if (count($folders) >= SourceFolder::MAX_PER_COLLECTION) {
          return $parent;
        }
        $folders[$key] = new SourceFolder($group, $name, $parent);
        $this->entityManager->persist($folders[$key]);
      }
      $parent = $folders[$key];
    }

    return $parent;
  }

  private static function shorten(string $text, int $length): string
  {
    return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)).'…' : $text;
  }
}
