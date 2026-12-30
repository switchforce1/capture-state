<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Environment;
use App\Entity\Team;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Environments, through the capture_access filter like collections: their owner, organization and group.
 *
 * @extends ServiceEntityRepository<Environment>
 */
class EnvironmentRepository extends ServiceEntityRepository
{
  use FindsByUuid;

  public function __construct(ManagerRegistry $registry)
  {
    parent::__construct($registry, Environment::class);
  }

  /**
   * @return list<Environment> those the user owns or that are shared with them, by name:
   *         what they may choose, list or edit, see sharedWith()
   */
  public function visible(User $user): array
  {
    return $this->sharedWith($this->createQueryBuilder('environment'), $user)
      ->orderBy('environment.name', 'ASC')
      ->addOrderBy('environment.id', 'ASC')
      ->getQuery()
      ->getResult();
  }

  /**
   * Keeps the environments the user owns or that are shared with them, by the rule
   * of collections (CaptureAccessFilter::sourceGroupAccess(), Environment::isSharedWith()):
   * an organization's to its participants, a group's to its members and the organization's owner,
   * and both to application administrators.
   * The filter alone also lets through those used by what the user sees.
   */
  public function sharedWith(QueryBuilder $queryBuilder, User $user): QueryBuilder
  {
    return $this->offeredTo($queryBuilder, $user);
  }

  /**
   * For a form: those shared with the user, and those already chosen ($kept), which
   * saving the form again must not drop even when someone else shared them.
   */
  public function offeredTo(QueryBuilder $queryBuilder, User $user, ?Environment ...$kept): QueryBuilder
  {
    $alias = $queryBuilder->getRootAliases()[0];
    $kept = array_values(array_filter($kept, static fn (?Environment $environment): bool => $environment?->getId() !== null));
    $queryBuilder
      ->leftJoin("$alias.organization", 'shared_organization')
      ->leftJoin("$alias.team", 'shared_team')
      ->andWhere(sprintf(
        '%1$s.owner = :shared_user OR (shared_organization.id IS NOT NULL AND ('
          .'shared_organization.owner = :shared_user'
          .' OR (shared_team.id IS NOT NULL AND :shared_user MEMBER OF shared_team.members)'
          .' OR (shared_team.id IS NULL AND (:shared_user MEMBER OF shared_organization.members'
          .' OR EXISTS (SELECT shared_any_team.id FROM %2$s shared_any_team WHERE shared_any_team.organization = shared_organization AND :shared_user MEMBER OF shared_any_team.members)))))'
          .'%3$s%4$s',
        $alias,
        Team::class,
        $user->isAdministrator() ? ' OR shared_organization.id IS NOT NULL' : '',
        $kept === [] ? '' : " OR $alias IN (:shared_kept)",
      ))
      ->setParameter('shared_user', $user);
    if ($kept !== []) {
      $queryBuilder->setParameter('shared_kept', $kept);
    }

    return $queryBuilder;
  }
}
