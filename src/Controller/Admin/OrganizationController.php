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

  /** The organization list moved to the EasyAdmin CRUD; keep old links working. */
  #[AdminRoute('', name: 'legacy_index', options: ['methods' => ['GET']])]
  public function legacyIndex(): Response
  {
    return $this->redirectToRoute('admin_organization_index', status: Response::HTTP_MOVED_PERMANENTLY);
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

    return $this->redirectToOrganization($organization);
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

    return $this->redirectToOrganization($target instanceof Team ? $target->getOrganization() : $target);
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

    return $this->redirectToOrganization($organization);
  }

  private function redirectToOrganization(Organization $organization): Response
  {
    return $this->redirectToRoute('admin_organization_detail', ['entityId' => $organization->getId()]);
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
