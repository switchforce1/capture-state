<?php

declare(strict_types=1);

namespace App\Entity;

use App\Permission\Scope;
use Doctrine\ORM\Mapping as ORM;

/** Who may edit it, among those who see it, see App\Permission\Permissions. */
trait HasEditing
{
  #[ORM\Column(length: 16, options: ['default' => Scope::INHERIT])]
  private string $editing = Scope::INHERIT;

  #[ORM\ManyToOne]
  #[ORM\JoinColumn(onDelete: 'SET NULL')]
  private ?Team $editingTeam = null;

  public function getEditing(): string
  {
    return $this->editing;
  }

  public function getEditingTeam(): ?Team
  {
    return $this->editingTeam;
  }

  public function restrictEditing(string $scope, ?Team $team = null): static
  {
    self::checkScope($scope, $team);
    $this->editing = $scope;
    $this->editingTeam = $team;

    return $this;
  }

  private static function checkScope(string $scope, ?Team $team): void
  {
    if (!in_array($scope, [Scope::INHERIT, Scope::TEAM, Scope::PRIVATE], true) || ($scope === Scope::TEAM) !== ($team !== null)) {
      throw new \InvalidArgumentException("Invalid scope $scope.");
    }
  }
}
