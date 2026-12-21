<?php

declare(strict_types=1);

namespace App\Check;

use App\Entity\Snapshot;

/**
 * What the verifications of a capture see: its HTTP status, its response
 * headers (lowercase name => values) and its parsed content; its response time
 * and size for the path rules on them. The raw content
 * and the response schema of its source serve the JSON Schema rules only.
 */
final readonly class CheckedCapture
{
  /** Headers never sent to an AI provider: they may hold session tokens. */
  public const PRIVATE_HEADERS = ['set-cookie', 'set-cookie2', 'authorization', 'proxy-authenticate', 'www-authenticate'];

  /**
   * @param array<string, list<string>> $headers
   */
  public function __construct(
    public ?int $status,
    public array $headers,
    public mixed $content,
    public ?string $raw = null,
    public ?string $schema = null,
    public ?int $durationMs = null,
    public ?int $size = null,
  ) {
  }

  public static function fromSnapshot(Snapshot $snapshot): self
  {
    return new self(
      $snapshot->getStatusCode(),
      $snapshot->getResponseHeaders() ?? [],
      $snapshot->getData(),
      $snapshot->getRawData(),
      $snapshot->getSource()?->getResponseSchema(),
      $snapshot->getDurationMs(),
      $snapshot->getSize(),
    );
  }

  /** The values of a header, joined like in HTTP, or null when the response did not have it. */
  public function header(string $name): ?string
  {
    $values = $this->headers[strtolower(trim($name))] ?? null;

    return $values === null ? null : implode(', ', (array) $values);
  }

  /**
   * @return array{status: ?int, headers: object, content: mixed} the headers as an object, even when there are none
   */
  public function toArray(): array
  {
    return ['status' => $this->status, 'headers' => (object) $this->headers, 'content' => $this->content];
  }

  /** @return array{status: ?int, headers: object, content: mixed} */
  public function forAi(): array
  {
    return array_replace($this->toArray(), ['headers' => (object) array_diff_key($this->headers, array_flip(self::PRIVATE_HEADERS))]);
  }
}
