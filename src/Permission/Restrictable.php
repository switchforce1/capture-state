<?php

declare(strict_types=1);

namespace App\Permission;

use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;

/** What holds its own visibility and edit right: a collection, a source, a capture, a scenario. */
interface Restrictable
{
  public function getId(): ?int;

  public function getOwner(): ?User;

  /** One of Scope. A collection's follows its organization and group; the others only restrict their parent's. */
  public function getVisibility(): string;

  public function getVisibilityTeam(): ?Team;

  /** INHERIT, TEAM or PRIVATE. */
  public function getEditing(): string;

  public function getEditingTeam(): ?Team;

  public function restrictEditing(string $scope, ?Team $team = null): static;

  /** What it inherits from: null for a collection. */
  public function getPermissionParent(): ?self;

  public function getPermissionCollection(): ?SourceGroup;
}
