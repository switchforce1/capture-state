<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Organization;
use App\Entity\Team;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Organization>
 */
class OrganizationRepository extends ServiceEntityRepository
{
  use FindsByUuid;

  public function __construct(ManagerRegistry $registry)
  {
    parent::__construct($registry, Organization::class);
  }

  /**
   * Keeps the organizations the user owns or belongs to, directly or through a
   * team. The capture_access SQL filter does not cover organizations.
   */
  public function restrictToParticipant(QueryBuilder $queryBuilder, User $user): QueryBuilder
  {
    return $queryBuilder
      ->andWhere(sprintf(
        '(%1$s.owner = :participant OR :participant MEMBER OF %1$s.members OR EXISTS ('
          .'SELECT participant_team.id FROM %2$s participant_team '
          .'WHERE participant_team.organization = %1$s AND :participant MEMBER OF participant_team.members))',
        $queryBuilder->getRootAliases()[0],
        Team::class,
      ))
      ->setParameter('participant', $user);
  }

  /** For a list, a filter or a form: all of them for an application administrator, their own for anyone else. */
  public function offeredTo(QueryBuilder $queryBuilder, User $user): QueryBuilder
  {
    return $user->isAdministrator() ? $queryBuilder : $this->restrictToParticipant($queryBuilder, $user);
  }

  /** @return list<Organization> those the user may work in, by name, see offeredTo() */
  public function selectableBy(User $user): array
  {
    return $this->offeredTo($this->createQueryBuilder('organization'), $user)
      ->orderBy('organization.name', 'ASC')
      ->addOrderBy('organization.id', 'ASC')
      ->getQuery()
      ->getResult();
  }

  /** @return list<Organization> whose blocked addresses the user manages, by name, see UrlRuleCrudController: every one for an application administrator, those they own for anyone else */
  public function blockableBy(User $user): array
  {
    return $this->findBy($user->isAdministrator() ? [] : ['owner' => $user], ['name' => 'ASC', 'id' => 'ASC']);
  }

  /** @return list<Organization> those the user owns or belongs to, by name */
  public function participatedBy(User $user): array
  {
    return $this->restrictToParticipant($this->createQueryBuilder('organization'), $user)
      ->orderBy('organization.name', 'ASC')
      ->addOrderBy('organization.id', 'ASC')
      ->getQuery()
      ->getResult();
  }

  /**
   * The network exceptions of every organization the user owns or belongs to, directly
   * or through a team: what the webhooks of their notification channels may reach.
   *
   * @return list<string>
   */
  public function networkExceptionsOf(int $userId): array
  {
    $rows = $this->getEntityManager()->getConnection()->fetchFirstColumn(
      'SELECT o.network_exceptions FROM organization o
       WHERE o.network_exceptions IS NOT NULL AND (
         o.owner_id = :user
         OR EXISTS (SELECT 1 FROM organization_member m WHERE m.organization_id = o.id AND m.user_id = :user)
         OR EXISTS (SELECT 1 FROM team t JOIN team_member tm ON tm.team_id = t.id WHERE t.organization_id = o.id AND tm.user_id = :user)
       ) ORDER BY o.id',
      ['user' => $userId],
    );
    $entries = [];
    foreach ($rows as $row) {
      $decoded = json_decode((string) $row, true);
      foreach (is_array($decoded) ? $decoded : [] as $entry) {
        if (is_string($entry)) {
          $entries[] = $entry;
        }
      }
    }

    return array_values(array_unique($entries));
  }
}
