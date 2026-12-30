<?php

declare(strict_types=1);

namespace App\Twig;

use App\Identifier\Uuids;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** The UUIDs of rows that a page only knows by id, such as those named in the JSON columns, for its links. */
final class UuidExtension extends AbstractExtension
{
  public function __construct(private readonly Uuids $uuids)
  {
  }

  public function getFunctions(): array
  {
    return [new TwigFunction('cs_uuids', $this->uuids->uuids(...))];
  }
}
