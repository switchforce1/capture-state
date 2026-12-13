<?php

declare(strict_types=1);

namespace App\Ai;

/** A text file joined to a request to an AI provider, such as a complete capture. */
final readonly class AiFile
{
  public function __construct(
    public string $name,
    public string $mediaType,
    public string $content,
  ) {
  }
}
