<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CaptureSchedule;
use App\Entity\Source;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Query\ForUpdate\ConflictResolutionMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CaptureSchedule>
 */
class CaptureScheduleRepository extends ServiceEntityRepository
{
  use FindsByUuid;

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

  /**
   * The schedules that capture the source, so that verifications of its captures fit them:
   * on the source itself, comparing it with another, or on its collection. Through the
   * query builder, so the capture_access filter applies.
   *
   * @return list<CaptureSchedule>
   */
  public function capturing(Source $source): array
  {
    $query = $this->createQueryBuilder('schedule')
      ->where('(schedule.targetType = :sourceTarget AND (schedule.source = :source OR schedule.comparedSource = :source))')
      ->setParameter('sourceTarget', CaptureSchedule::TARGET_SOURCE)
      ->setParameter('source', $source)
      ->orderBy('schedule.name', 'ASC')
      ->addOrderBy('schedule.id', 'ASC');
    if ($source->getSourceGroup() !== null) {
      $query->orWhere('(schedule.targetType = :collectionTarget AND schedule.sourceGroup = :collection)')
        ->setParameter('collectionTarget', CaptureSchedule::TARGET_COLLECTION)
        ->setParameter('collection', $source->getSourceGroup());
    }

    return $query->getQuery()->getResult();
  }
}
