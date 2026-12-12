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
}
