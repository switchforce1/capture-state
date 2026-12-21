<?php

declare(strict_types=1);

namespace App\Import;

/**
 * What an OpenAPI document or a Postman collection describes: a collection of
 * sources and the variables they use, which become its default environment.
 */
final class ImportedCollection
{
  /** @var list<ImportedSource> */
  public array $sources = [];
  /** @var array<string, string> plain variables, name => value */
  public array $variables = [];
  /** @var array<string, string> secrets (tokens, keys), name => value, often empty for the user to fill */
  public array $secrets = [];
  /** Requests left out: unsafe methods not asked for, or beyond the limit. */
  public int $skipped = 0;

  public function __construct(
    public readonly string $format,
    public string $name,
    public ?string $description = null,
  ) {
  }
}
