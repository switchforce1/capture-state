<?php

declare(strict_types=1);

namespace App\Entity;

use App\Permission\Scope;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/** Who may edit it, among those who see it, see App\Permission\Permissions. Each class names its join table. */
trait HasEditing
{
  #[ORM\Column(length: 16, options: ['default' => Scope::INHERIT])]
  private string $editing = Scope::INHERIT;

  /** @var Collection<int, Team> */
  #[ORM\ManyToMany(targetEntity: Team::class)]
  private Collection $editingTeams;

  public function getEditing(): string
  {
    return $this->editing;
  }

  /** @return list<Team> */
  public function getEditingTeams(): array
  {
    return self::sorted($this->editingTeams);
  }

  public function restrictEditing(string $scope, Team ...$teams): static
  {
    self::checkScope($scope, $teams);
    $this->editing = $scope;
    self::replace($this->editingTeams, $teams);

    return $this;
  }

  private function initializeEditing(): void
  {
    $this->editingTeams = new ArrayCollection();
  }

  /** @param array<Team> $teams */
  private static function checkScope(string $scope, array $teams): void
  {
    if (!in_array($scope, [Scope::INHERIT, Scope::TEAM, Scope::PRIVATE], true) || ($scope === Scope::TEAM) !== ($teams !== [])) {
      throw new \InvalidArgumentException("Invalid scope $scope.");
    }
  }

  /**
   * @param Collection<int, Team> $current
   * @param array<Team>           $teams
   */
  private static function replace(Collection $current, array $teams): void
  {
    foreach ($current->toArray() as $team) {
      if (!in_array($team, $teams, true)) {
        $current->removeElement($team);
      }
    }
    foreach ($teams as $team) {
      if (!$current->contains($team)) {
        $current->add($team);
      }
    }
  }

  /**
   * @param Collection<int, Team> $teams
   *
   * @return list<Team> by name
   */
  private static function sorted(Collection $teams): array
  {
    $sorted = array_values($teams->toArray());
    usort($sorted, static fn (Team $a, Team $b): int => strnatcasecmp($a->getName(), $b->getName()));

    return $sorted;
  }
}
