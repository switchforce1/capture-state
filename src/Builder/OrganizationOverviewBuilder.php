<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Organization;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
use App\Organization\OrganizationRoles;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Gathers what the pages of an organization and of its groups show to one user: the owner
 * manages everything, a member only sees the groups they belong to, and an application administrator
 * manages every organization and reads its collections (CaptureAccessFilter).
 */
final class OrganizationOverviewBuilder
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly ?OrganizationRoles $roles = null,
  ) {
  }

  /**
   * @return array{
   *   can_manage: bool,
   *   is_owner: bool,
   *   can_set_network: bool,
   *   is_supervisor: bool,
   *   my_role: ?string,
   *   member_roles: array<int, string>,
   *   team_roles: array<int, array<int, string>>,
   *   teams: list<Team>,
   *   organization_sources: list<SourceGroup>,
   *   sources_by_team: array<int, list<SourceGroup>>,
   *   unassigned: list<SourceGroup>,
   * }
   */
  public function build(Organization $organization, User $user): array
  {
    // The owner, an admin or an application administrator: they manage members, groups and roles; the
    // network is not for the organization's admins.
    $isOwner = $organization->isManagedBy($user);
    $canManage = $isOwner || ($this->roles?->manages($user, $organization) ?? false);
    $teams = array_values(array_filter(
      $organization->getTeams()->toArray(),
      static fn (Team $team): bool => $canManage || $team->getMembers()->contains($user),
    ));

    $organizationSources = [];
    $sourcesByTeam = [];
    foreach ($organization->getSourceGroups() as $sourceGroup) {
      if ($sourceGroup->getTeams() === []) {
        $organizationSources[] = $sourceGroup;
      }
      foreach ($sourceGroup->getTeams() as $team) {
        if (in_array($team, $teams, true)) {
          $sourcesByTeam[$team->getId()][] = $sourceGroup;
        }
      }
    }

    $unassigned = $canManage
      ? $this->entityManager->getRepository(SourceGroup::class)
        ->findBy(['owner' => $user, 'organization' => null], ['name' => 'ASC'])
      : [];

    $teamRoles = [];
    foreach ($teams as $team) {
      $teamRoles[$team->getId()] = $this->roles?->teamRoles($team) ?? [];
    }

    return [
      'can_manage' => $canManage,
      'is_owner' => $isOwner,
      'can_set_network' => $isOwner || $user->isAdministrator(),
      // There as an application administrator only.
      'is_supervisor' => $user->isAdministrator() && !$organization->hasParticipant($user),
      'my_role' => $this->roles?->forScope($user, $organization),
      'member_roles' => $this->roles?->organizationRoles($organization) ?? [],
      'team_roles' => $teamRoles,
      'teams' => $teams,
      'organization_sources' => $organizationSources,
      'sources_by_team' => $sourcesByTeam,
      'unassigned' => array_values($unassigned),
    ];
  }
}
