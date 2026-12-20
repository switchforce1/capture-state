<?php

declare(strict_types=1);

namespace App\Comparison;

/** A line of comparison rules that cannot be read: the translation key of the error, and its line. */
final class RulesSyntaxException extends \InvalidArgumentException
{
  /** @param array<string, mixed> $parameters */
  public function __construct(string $key, public readonly int $ruleLine, public readonly array $parameters = [])
  {
    parent::__construct($key);
  }
}
