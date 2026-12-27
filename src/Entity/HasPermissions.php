<?php

declare(strict_types=1);

namespace App\Entity;

use App\Permission\Scope;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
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

  /**
   * Its groups deleted, only the owner is left: never more people.
   *
   * @var Collection<int, Team>
   */
  #[ORM\ManyToMany(targetEntity: Team::class)]
  private Collection $visibilityTeams;

  public function getVisibility(): string
  {
    return $this->visibility;
  }

  /** @return list<Team> */
  public function getVisibilityTeams(): array
  {
    return self::sorted($this->visibilityTeams);
  }

  public function restrictVisibility(string $scope, Team ...$teams): static
  {
    self::checkScope($scope, $teams);
    $this->visibility = $scope;
    self::replace($this->visibilityTeams, $teams);

    return $this;
  }

  public function getPermissionCollection(): ?SourceGroup
  {
    return $this->getPermissionParent()?->getPermissionCollection();
  }

  private function initializePermissions(): void
  {
    $this->initializeEditing();
    $this->visibilityTeams = new ArrayCollection();
  }
}
