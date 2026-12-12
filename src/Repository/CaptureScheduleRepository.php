<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CaptureSchedule;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Query\ForUpdate\ConflictResolutionMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CaptureSchedule>
 */
class CaptureScheduleRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $registry)
  {
    parent::__construct($registry, CaptureSchedule::class);
  }

  /**
   * Locks the schedules due at $now, skipping the rows another worker holds,
   * so that each run is dispatched once. Call it inside a transaction.
   *
   * @return list<int>
   */
  public function lockDueIds(\DateTimeImmutable $now, int $limit = 100): array
  {
    $ids = $this->getEntityManager()->getConnection()->createQueryBuilder()
      ->select('id')
      ->from('capture_schedule')
      ->where('enabled = true')
      ->andWhere('next_run_at IS NOT NULL')
      ->andWhere('next_run_at <= :now')
      ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
      ->orderBy('next_run_at')
      ->setMaxResults($limit)
      ->forUpdate(ConflictResolutionMode::SKIP_LOCKED)
      ->fetchFirstColumn();

    return array_map(intval(...), $ids);
  }
}
