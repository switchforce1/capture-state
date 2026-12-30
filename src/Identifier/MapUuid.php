<?php

declare(strict_types=1);

namespace App\Identifier;

use Symfony\Component\HttpKernel\Attribute\ValueResolver;

/** Gives a controller the id of the row that its URL names by UUID, see UuidValueResolver. */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class MapUuid extends ValueResolver
{
  /** @param string $table one of Uuids::TABLES */
  public function __construct(public readonly string $table)
  {
    parent::__construct(UuidValueResolver::class);
  }
}
