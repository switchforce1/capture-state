<?php

declare(strict_types=1);

namespace App\Import;

use App\Entity\SourceType;

/**
 * One request read from an OpenAPI document or a Postman collection, before it
 * becomes a Source. Its values may use {{variables}} of the imported environment.
 */
final readonly class ImportedSource
{
  /**
   * @param list<string>          $folder  folder names from the root, see SourceFolder::MAX_DEPTH
   * @param array<string, string> $headers
   * @param array<string, string> $query
   */
  public function __construct(
    public string $label,
    public string $method,
    public string $url,
    public SourceType $type = SourceType::JSON_URL,
    public array $folder = [],
    public array $headers = [],
    public array $query = [],
    public ?string $body = null,
    /** JSON Schema of the response content, see Source::$responseSchema */
    public ?string $responseSchema = null,
  ) {
  }
}
