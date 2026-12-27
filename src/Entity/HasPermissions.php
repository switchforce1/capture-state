<?php

declare(strict_types=1);

namespace App\Entity;

use App\Permission\Scope;
use Doctrine\ORM\Mapping as ORM;

/**
 * Who sees and edits an element of a collection: as its parent by default, or fewer people. Applied by
 * App\Security\CaptureAccessFilter (visibility) and App\Organization\CollectionAccess (edit right).
 */
trait HasPermissions
{
  use HasEditing;

  #[ORM\Column(length: 16, options: ['default' => Scope::INHERIT])]
  private string $visibility = Scope::INHERIT;

  /** Its group deleted, only the owner is left: never more people. */
  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Team $visibilityTeam = null;

  public function getVisibility(): string
  {
    return $this->visibility;
  }

  public function getVisibilityTeam(): ?Team
  {
    return $this->visibilityTeam;
  }

  public function restrictVisibility(string $scope, ?Team $team = null): static
  {
    self::checkScope($scope, $team);
    $this->visibility = $scope;
    $this->visibilityTeam = $team;

    return $this;
  }

  public function getPermissionCollection(): ?SourceGroup
  {
    return $this->getPermissionParent()?->getPermissionCollection();
  }
}
