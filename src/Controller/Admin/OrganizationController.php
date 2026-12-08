<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Organization;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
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
  public function __construct(private readonly EntityManagerInterface $entityManager)
  {
  }

  #[AdminRoute('', name: 'index', options: ['methods' => ['GET']])]
  public function index(#[CurrentUser] User $user): Response
  {
    $organizations = $this->entityManager->getRepository(Organization::class)
      ->findBy(['owner' => $user], ['name' => 'ASC']);
    $teams = $this->entityManager->getRepository(Team::class)->createQueryBuilder('team')
      ->addSelect('organization', 'participant')
      ->join('team.organization', 'organization')
      ->leftJoin('team.members', 'participant')
      ->where('organization.owner = :user')
      ->setParameter('user', $user)
      ->orderBy('team.name', 'ASC')
      ->getQuery()->getResult();
    $teamsByOrganization = [];
    foreach ($teams as $team) {
      $teamsByOrganization[$team->getOrganization()->getId()][] = $team;
    }

    $memberships = $this->entityManager->getRepository(Team::class)->createQueryBuilder('team')
      ->addSelect('organization')
      ->join('team.organization', 'organization')
      ->where(':user MEMBER OF team.members')
      ->andWhere('organization.owner <> :user')
      ->setParameter('user', $user)
      ->orderBy('team.name', 'ASC')
      ->getQuery()->getResult();
    $memberOrganizations = $this->entityManager->getRepository(Organization::class)->createQueryBuilder('organization')
      ->leftJoin(Team::class, 'team', 'WITH', 'team.organization = organization AND :user MEMBER OF team.members')
      ->where('organization.owner <> :user')
      ->andWhere(':user MEMBER OF organization.members OR team.id IS NOT NULL')
      ->setParameter('user', $user)
      ->orderBy('organization.name', 'ASC')
      ->getQuery()->getResult();

    $sourceGroups = $this->entityManager->getRepository(SourceGroup::class)
      ->findBy(['owner' => $user], ['name' => 'ASC']);
    $unassigned = [];
    $assignedByOrganization = [];
    $assignedByTeam = [];
    foreach ($sourceGroups as $sourceGroup) {
      if ($sourceGroup->getTeam() !== null) {
        $assignedByTeam[$sourceGroup->getTeam()->getId()][] = $sourceGroup;
      } elseif ($sourceGroup->getOrganization() !== null) {
        $assignedByOrganization[$sourceGroup->getOrganization()->getId()][] = $sourceGroup;
      } else {
        $unassigned[] = $sourceGroup;
      }
    }

    return $this->render('admin/security/organizations.html.twig', [
      'organizations' => $organizations,
      'teams_by_organization' => $teamsByOrganization,
      'memberships' => $memberships,
      'member_organizations' => $memberOrganizations,
      'unassigned' => $unassigned,
      'assigned_by_team' => $assignedByTeam,
      'assigned_by_organization' => $assignedByOrganization,
    ]);
  }

  #[AdminRoute('', name: 'create', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('create_organization')]
  public function create(Request $request, #[CurrentUser] User $user): Response
  {
    $name = $this->readName($request);
    if ($name !== null) {
      $this->entityManager->persist(new Organization($name, $user));
      $this->entityManager->flush();
      $this->addFlash('success', 'Organisation créée.');
    }

    return $this->redirectToRoute('admin_organizations_index');
  }

  #[AdminRoute('/{id}/teams', name: 'create_team', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('create_team')]
  public function createTeam(int $id, Request $request, #[CurrentUser] User $user): Response
  {
    $organization = $this->findManagedOrganization($id, $user);

    $name = $this->readName($request);
    if ($name !== null) {
      $this->entityManager->persist(new Team($name, $organization));
      $this->entityManager->flush();
      $this->addFlash('success', 'Groupe créé.');
    }

    return $this->redirectToRoute('admin_organizations_index');
  }

  #[AdminRoute('/teams/{id}/membership', name: 'membership', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('team_membership')]
  public function updateMembership(int $id, Request $request, #[CurrentUser] User $user): Response
  {
    return $this->changeMembership($request, $user, $this->findManagedTeam($id, $user));
  }

  #[AdminRoute('/{id}/membership', name: 'organization_membership', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('organization_membership')]
  public function updateOrganizationMembership(int $id, Request $request, #[CurrentUser] User $user): Response
  {
    return $this->changeMembership($request, $user, $this->findManagedOrganization($id, $user));
  }

  private function changeMembership(Request $request, User $user, Organization|Team $target): Response
  {
    $operation = $request->request->getString('operation');
    if (!in_array($operation, ['add', 'remove'], true)) {
      throw new BadRequestHttpException();
    }

    $this->entityManager->wrapInTransaction(function () use ($target, $request, $user, $operation): void {
      $this->entityManager->lock($target, LockMode::PESSIMISTIC_WRITE);
      $member = $this->entityManager->getRepository(User::class)
        ->findOneBy(['email' => User::normalizeEmail($request->request->getString('email'))]);
      if ($member === null) {
        $this->addFlash('warning', 'Aucun compte ne correspond à cette adresse.');
        return;
      }

      if ($member === $user) {
        $this->addFlash('info', 'Le propriétaire de l’organisation a déjà accès à ses groupes.');
        return;
      }

      if ($operation === 'add') {
        $target->addMember($member);
        $this->addFlash('success', 'Membre ajouté.');
      } else {
        $target->removeMember($member);
        $this->addFlash('success', 'Membre retiré.');
      }
    });

    return $this->redirectToRoute('admin_organizations_index');
  }

  #[AdminRoute('/teams/{id}/sources', name: 'attach', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('attach_source_group')]
  public function attach(int $id, Request $request, #[CurrentUser] User $user): Response
  {
    $team = $this->findManagedTeam($id, $user);

    return $this->attachSourceGroup($request, $user, $team->getOrganization(), $team);
  }

  #[AdminRoute('/{id}/sources', name: 'attach_to_organization', options: ['methods' => ['POST']])]
  #[IsCsrfTokenValid('attach_to_organization')]
  public function attachToOrganization(int $id, Request $request, #[CurrentUser] User $user): Response
  {
    return $this->attachSourceGroup($request, $user, $this->findManagedOrganization($id, $user));
  }

  private function attachSourceGroup(Request $request, User $user, Organization $organization, ?Team $team = null): Response
  {
    $this->entityManager->wrapInTransaction(function () use ($request, $organization, $team, $user): void {
      $sourceGroup = $this->entityManager->getRepository(SourceGroup::class)
        ->find($request->request->getInt('source_group'));
      if ($sourceGroup === null || $sourceGroup->getOwner() !== $user) {
        throw $this->createNotFoundException();
      }

      $this->entityManager->refresh($sourceGroup, LockMode::PESSIMISTIC_WRITE);
      if ($sourceGroup->getOrganization() !== null && $sourceGroup->getOrganization() !== $organization) {
        $this->addFlash('warning', 'Cette collection de sources est déjà rattachée à une autre organisation.');
        return;
      }
      if ($team !== null && $sourceGroup->getTeam() !== null && $sourceGroup->getTeam() !== $team) {
        $this->addFlash('warning', 'Cette collection de sources est déjà rattachée à un autre groupe.');
        return;
      }

      if ($team === null) {
        $sourceGroup->assignToOrganization($organization);
      } else {
        $sourceGroup->assignToTeam($team);
      }
      $this->addFlash('success', 'Collection de sources rattachée.');
    });

    return $this->redirectToRoute('admin_organizations_index');
  }

  private function findManagedOrganization(int $id, User $user): Organization
  {
    $organization = $this->entityManager->getRepository(Organization::class)
      ->findOneBy(['id' => $id, 'owner' => $user]);
    if ($organization === null) {
      throw $this->createNotFoundException();
    }

    return $organization;
  }

  private function findManagedTeam(int $id, User $user): Team
  {
    $team = $this->entityManager->getRepository(Team::class)->find($id);
    if ($team === null || $team->getOrganization()->getOwner() !== $user) {
      throw $this->createNotFoundException();
    }

    return $team;
  }

  private function readName(Request $request): ?string
  {
    $name = trim($request->request->getString('name'));
    if ($name === '' || mb_strlen($name) > 255) {
      $this->addFlash('warning', 'Saisissez un nom de 1 à 255 caractères.');
      return null;
    }

    return $name;
  }
}
