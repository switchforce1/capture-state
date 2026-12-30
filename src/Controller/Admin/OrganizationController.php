<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLog;
use App\Builder\OrganizationOverviewBuilder;
use App\Builder\TeamListBuilder;
use App\Entity\Organization;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
use App\Http\NetworkExceptions;
use App\Identifier\Uuids;
use App\Organization\OrganizationRoles;
use App\Translation\TranslatesMessages;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

#[AdminRoute('/organizations', name: 'organizations')]
final class OrganizationController extends AbstractController
{
  use TranslatesMessages;

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly OrganizationRoles $roles,
    private readonly AuditLog $audit,
  ) {
  }

  /** The organization list moved to the EasyAdmin CRUD; keep old links working. */
  #[AdminRoute('', name: 'legacy_index', options: ['methods' => ['GET']])]
  public function legacyIndex(): Response
  {
    return $this->redirectToRoute('admin_organization_index', status: Response::HTTP_MOVED_PERMANENTLY);
  }

  #[AdminRoute('/{id}/teams', name: 'create_team', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('create_team')]
  public function createTeam(string $id, Request $request, #[CurrentUser] User $user): Response
  {
    $organization = $this->findManagedOrganization($id, $user);

    $name = $this->readName($request);
    if ($name !== null) {
      $this->entityManager->persist(new Team($name, $organization));
      $this->entityManager->flush();
      $this->audit->record(AuditLog::ORGANIZATION_UPDATED, 'organization', $organization->getId(), $organization->getName(), $organization, ['fields' => ['teams'], 'team' => $name]);
      $this->flash('success', 'flash.group_created');
    }

    return $this->redirectToOrganization($organization);
  }

  /** A group, its members and collections: for those who manage its organization, its members and application administrators. */
  #[AdminRoute('/teams/{id}', name: 'team_detail', options: ['methods' => ['GET']])]
  public function team(string $id, Request $request, #[CurrentUser] User $user, OrganizationOverviewBuilder $overviewBuilder, TeamListBuilder $lists): Response
  {
    $team = $this->entityManager->getRepository(Team::class)->findOneBy(['uuid' => Uuids::valid($id)]) ?? throw $this->createNotFoundException();
    $organization = $team->getOrganization();
    $overview = $overviewBuilder->build($organization, $user);
    if (!in_array($team, $overview['teams'], true)) {
      throw $this->createNotFoundException();
    }

    return $this->render('admin/organization/team.html.twig', [
      'team' => $team,
      'organization' => $organization,
      'can_manage' => $overview['can_manage'],
      'is_supervisor' => $overview['is_supervisor'],
      'can_block_urls' => $overview['can_set_network'],
      'collection_count' => count($overview['sources_by_team'][$team->getId()] ?? []),
      'members' => $lists->members($team, $request->query->all()),
      'collections' => $lists->collections($team, $request->query->all()),
      // Each list keeps the criteria of the other in its links.
      'list_params' => ['id' => $id] + TeamListBuilder::criteria($request->query->all()),
      // Only their owner attaches them, see attachSourceGroup().
      'attachable' => array_values(array_filter([...$overview['unassigned'], ...$overview['organization_sources']], static fn (SourceGroup $group): bool => $group->getOwner() === $user)),
    ]);
  }

  #[AdminRoute('/teams/{id}/membership', name: 'membership', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('team_membership')]
  public function updateMembership(string $id, Request $request, #[CurrentUser] User $user): Response
  {
    return $this->changeMembership($request, $user, $this->findManagedTeam($id, $user));
  }

  #[AdminRoute('/{id}/membership', name: 'organization_membership', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('organization_membership')]
  public function updateOrganizationMembership(string $id, Request $request, #[CurrentUser] User $user): Response
  {
    return $this->changeMembership($request, $user, $this->findManagedOrganization($id, $user));
  }

  /**
   * Adds a member with a role (editor by default), removes one, or changes a member's role:
   * by the owner or an admin of the organization, or an application administrator, recorded in the audit log.
   */
  private function changeMembership(Request $request, User $user, Organization|Team $target): Response
  {
    $operation = $request->request->getString('operation');
    $role = $request->request->getString('role', OrganizationRoles::EDITOR);
    if (!in_array($operation, ['add', 'remove', 'role'], true) || !OrganizationRoles::isValid($role)) {
      throw new BadRequestHttpException();
    }
    $organization = $target instanceof Team ? $target->getOrganization() : $target;

    $this->entityManager->wrapInTransaction(function () use ($target, $request, $user, $operation, $role, $organization): void {
      $this->entityManager->lock($target, LockMode::PESSIMISTIC_WRITE);
      $member = $this->entityManager->getRepository(User::class)
        ->findOneBy(['email' => User::normalizeEmail($request->request->getString('email'))]);
      if ($member === null) {
        $this->flash('warning', 'flash.no_such_account');
        return;
      }

      // An application administrator may join an organization, and leave it.
      if ($member === $organization->getOwner() || ($member === $user && $operation !== 'role' && !$user->isAdministrator())) {
        $this->flash('info', 'flash.owner_has_access');
        return;
      }
      $scope = ['scope' => $target instanceof Team ? 'team' : 'organization', 'team' => $target instanceof Team ? $target->getName() : null];

      if ($operation === 'add') {
        $target->addMember($member);
        $this->entityManager->flush();
        $this->roles->setRole($target, $member, $role);
        $this->audit->record(AuditLog::MEMBER_ADDED, 'user', $member->getId(), $member->getUserIdentifier(), $organization, $scope + ['role' => $role]);
        $this->flash('success', 'flash.member_added');
      } elseif ($operation === 'role') {
        if (!$this->roles->setRole($target, $member, $role)) {
          $this->flash('warning', 'flash.no_such_account');
          return;
        }
        $this->audit->record(AuditLog::MEMBER_ROLE, 'user', $member->getId(), $member->getUserIdentifier(), $organization, $scope + ['role' => $role]);
        $this->flash('success', 'organization.flash.role_changed', ['email' => $member->getUserIdentifier(), 'role' => $this->trans('organization.role.'.$role)]);
      } else {
        $target->removeMember($member);
        $this->audit->record(AuditLog::MEMBER_REMOVED, 'user', $member->getId(), $member->getUserIdentifier(), $organization, $scope);
        $this->flash('success', 'flash.member_removed');
      }
    });

    return $target instanceof Team ? $this->redirectToTeam($target, $request) : $this->redirectToOrganization($target);
  }

  #[AdminRoute('/teams/{id}/sources', name: 'attach', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('attach_source_group')]
  public function attach(string $id, Request $request, #[CurrentUser] User $user): Response
  {
    $team = $this->findManagedTeam($id, $user);

    return $this->attachSourceGroup($request, $user, $team->getOrganization(), $team);
  }

  #[AdminRoute('/{id}/sources', name: 'attach_to_organization', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('attach_to_organization')]
  public function attachToOrganization(string $id, Request $request, #[CurrentUser] User $user): Response
  {
    return $this->attachSourceGroup($request, $user, $this->findManagedOrganization($id, $user));
  }

  private function attachSourceGroup(Request $request, User $user, Organization $organization, ?Team $team = null): Response
  {
    $this->entityManager->wrapInTransaction(function () use ($request, $organization, $team, $user): void {
      $sourceGroup = $this->entityManager->getRepository(SourceGroup::class)
        ->findOneBy(['uuid' => Uuids::valid($request->request->getString('source_group'))]);
      if ($sourceGroup === null || $sourceGroup->getOwner() !== $user) {
        throw $this->createNotFoundException();
      }

      $this->entityManager->refresh($sourceGroup, LockMode::PESSIMISTIC_WRITE);
      if ($sourceGroup->getOrganization() !== null && $sourceGroup->getOrganization() !== $organization) {
        $this->flash('warning', 'flash.collection_in_other_organization');
        return;
      }

      if ($team === null) {
        $sourceGroup->assignToOrganization($organization);
      } else {
        $sourceGroup->assignToTeam($team);
      }
      $this->audit->record(AuditLog::PERMISSIONS_CHANGED, 'collection', $sourceGroup->getId(), $sourceGroup->getName(), $organization, ['permissions' => ['visibility']]);
      $this->flash('success', 'flash.collection_attached');
    });

    return $team === null ? $this->redirectToOrganization($organization) : $this->redirectToTeam($team, $request);
  }

  /**
   * The network exceptions of the organization, by its owner or an application administrator: one entry per line, each
   * within the ranges the operator opened, see NetworkExceptions. Nothing is saved
   * while one entry is refused.
   */
  #[AdminRoute('/{id}/network-exceptions', name: 'network_exceptions', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('organization_network')]
  public function updateNetworkExceptions(string $id, Request $request, #[CurrentUser] User $user, NetworkExceptions $exceptions): Response
  {
    // Not the organization's admins: what the network lets through is its owner's responsibility.
    $organization = $this->entityManager->getRepository(Organization::class)->findOneBy(['uuid' => Uuids::valid($id)]);
    if ($organization === null || (!$organization->isManagedBy($user) && !$user->isAdministrator())) {
      throw $this->createNotFoundException();
    }
    $entries = NetworkExceptions::parse($request->request->getString('entries'));
    if (count($entries) > NetworkExceptions::MAX_ENTRIES) {
      $this->flash('danger', 'network_exception.error.too_many', ['max' => NetworkExceptions::MAX_ENTRIES]);

      return $this->redirectToOrganization($organization);
    }
    foreach ($entries as $entry) {
      if (($problem = $exceptions->problem($entry)) !== null) {
        $this->flash('danger', $problem[0], $problem[1]);

        return $this->redirectToOrganization($organization);
      }
    }
    $organization->setNetworkExceptions($entries);
    $this->entityManager->flush();
    $this->audit->record(AuditLog::ORGANIZATION_UPDATED, 'organization', $organization->getId(), $organization->getName(), $organization, ['fields' => ['networkExceptions']]);
    $this->flash('success', 'network_exception.flash.saved', ['count' => count($entries)]);

    return $this->redirectToOrganization($organization);
  }

  private function redirectToOrganization(Organization $organization): Response
  {
    return $this->redirectToRoute('admin_organization_detail', ['entityId' => $organization->getUuid()]);
  }

  /** Back to the group, its lists as they were: the forms keep their criteria in their URL. */
  private function redirectToTeam(Team $team, Request $request): Response
  {
    return $this->redirectToRoute('admin_organizations_team_detail', ['id' => $team->getUuid()] + TeamListBuilder::criteria($request->query->all()));
  }

  /** For its owner, a member given the admin role, or an application administrator. */
  private function findManagedOrganization(string $id, User $user): Organization
  {
    $organization = $this->entityManager->getRepository(Organization::class)->findOneBy(['uuid' => Uuids::valid($id)]);
    if ($organization === null || !$this->roles->manages($user, $organization)) {
      throw $this->createNotFoundException();
    }

    return $organization;
  }

  private function findManagedTeam(string $id, User $user): Team
  {
    $team = $this->entityManager->getRepository(Team::class)->findOneBy(['uuid' => Uuids::valid($id)]);
    if ($team === null || !$this->roles->manages($user, $team->getOrganization())) {
      throw $this->createNotFoundException();
    }

    return $team;
  }

  private function readName(Request $request): ?string
  {
    $name = trim($request->request->getString('name'));
    if ($name === '' || mb_strlen($name) > 255) {
      $this->flash('warning', 'flash.name_length');
      return null;
    }

    return $name;
  }
}
