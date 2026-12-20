<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Environment;
use App\Entity\SourceGroup;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Environments of the collections, through the capture_access filter like their collection.
 *
 * @extends ServiceEntityRepository<Environment>
 */
class EnvironmentRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $registry)
  {
    parent::__construct($registry, Environment::class);
  }

  /** @return list<Environment> the environments of a collection, the default one first */
  public function forGroup(SourceGroup $group): array
  {
    return $this->createQueryBuilder('environment')
      ->andWhere('environment.sourceGroup = :group')
      ->setParameter('group', $group)
      ->orderBy('environment.position', 'ASC')
      ->addOrderBy('environment.id', 'ASC')
      ->getQuery()
      ->getResult();
  }
}
