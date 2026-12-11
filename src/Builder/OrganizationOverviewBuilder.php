<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Organization;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Gathers what the organization detail page shows to one user: the owner
 * manages everything, a member only sees the groups they belong to.
 */
final class OrganizationOverviewBuilder
{
  public function __construct(private readonly EntityManagerInterface $entityManager)
  {
  }

  /**
   * @return array{
   *   can_manage: bool,
   *   teams: list<Team>,
   *   organization_sources: list<SourceGroup>,
   *   sources_by_team: array<int, list<SourceGroup>>,
   *   unassigned: list<SourceGroup>,
   * }
   */
  public function build(Organization $organization, User $user): array
  {
    $canManage = $organization->isManagedBy($user);
    $teams = array_values(array_filter(
      $organization->getTeams()->toArray(),
      static fn (Team $team): bool => $canManage || $team->getMembers()->contains($user),
    ));

    $organizationSources = [];
    $sourcesByTeam = [];
    foreach ($organization->getSourceGroups() as $sourceGroup) {
      $team = $sourceGroup->getTeam();
      if ($team === null) {
        $organizationSources[] = $sourceGroup;
      } elseif (in_array($team, $teams, true)) {
        $sourcesByTeam[$team->getId()][] = $sourceGroup;
      }
    }

    $unassigned = $canManage
      ? $this->entityManager->getRepository(SourceGroup::class)
        ->findBy(['owner' => $user, 'organization' => null], ['name' => 'ASC'])
      : [];

    return [
      'can_manage' => $canManage,
      'teams' => $teams,
      'organization_sources' => $organizationSources,
      'sources_by_team' => $sourcesByTeam,
      'unassigned' => array_values($unassigned),
    ];
  }
}
