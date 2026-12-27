<?php

declare(strict_types=1);

namespace App\Twig;

use App\Permission\Permissions;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Who sees and edits an element, its own setting or what it inherits. */
final class PermissionExtension extends AbstractExtension
{
  public function getFunctions(): array
  {
    return [
      new TwigFunction('cs_visibility', Permissions::visibility(...)),
      new TwigFunction('cs_editing', Permissions::editing(...)),
    ];
  }
}
