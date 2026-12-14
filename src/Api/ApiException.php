<?php

declare(strict_types=1);

namespace App\Api;

use App\Translation\TranslatableErrorTrait;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * An error of the API or of an MCP tool: an HTTP status, a stable code for
 * programs, and a translation key for people.
 */
final class ApiException extends \RuntimeException implements TranslatableInterface
{
  use TranslatableErrorTrait {
    __construct as private initialize;
  }

  /** @param array<string, mixed> $parameters */
  public function __construct(
    public readonly int $status,
    public readonly string $errorCode,
    string $key,
    array $parameters = [],
    /** Free text added to the translated message, such as the failures of a capture. @var list<string> */
    public readonly array $details = [],
  ) {
    $this->initialize($key, $parameters);
  }

  public static function notFound(string $resource): self
  {
    return new self(404, 'not_found', 'api.error.not_found', ['resource' => $resource]);
  }

  public static function invalid(string $parameter): self
  {
    return new self(422, 'invalid_parameter', 'api.error.invalid_parameter', ['parameter' => $parameter]);
  }
}
