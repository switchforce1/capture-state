<?php

declare(strict_types=1);

namespace App\Twig;

use App\Workspace\Workspace;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Provider\AdminContextProviderInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** The current organization and environment, for the selectors of the admin header. */
final class WorkspaceExtension extends AbstractExtension
{
  public function __construct(
    private readonly Workspace $workspace,
    private readonly AdminContextProviderInterface $context,
  ) {
  }

  public function getFunctions(): array
  {
    return [
      new TwigFunction('cs_workspace', fn (): Workspace => $this->workspace),
      new TwigFunction('cs_outside_workspace', $this->isOutside(...)),
    ];
  }

  /** Whether the page shows something the workspace leaves out, opened from a link. */
  public function isOutside(): bool
  {
    if ($this->workspace->organization() === null && $this->workspace->environment() === null) {
      return false;
    }
    if ($this->workspace->isElsewhere()) {
      return true;
    }
    $context = $this->context->getContext();
    $entity = $context?->getCrud() === null ? null : $context->getEntity();
    $id = $entity?->getInstance() === null ? null : $entity->getPrimaryKeyValue();

    return $id !== null && !$this->workspace->contains($entity->getFqcn(), (int) $id);
  }
}
