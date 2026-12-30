<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Runs are not covered by the capture_access SQL filter: always go through a
 * schedule that was loaded with it.
 *
 * @extends ServiceEntityRepository<CaptureScheduleRun>
 */
class CaptureScheduleRunRepository extends ServiceEntityRepository
{
  use FindsByUuid;

  public function __construct(ManagerRegistry $registry)
  {
    parent::__construct($registry, CaptureScheduleRun::class);
  }

  /** @return list<CaptureScheduleRun> Newest first. */
  public function latest(CaptureSchedule $schedule, int $limit = 20): array
  {
    return $this->findBy(['schedule' => $schedule], ['queuedAt' => 'DESC', 'id' => 'DESC'], $limit);
  }

  /** Whether a run queued after $since is still waiting or in progress. */
  public function hasActive(CaptureSchedule $schedule, \DateTimeImmutable $since): bool
  {
    return $this->countSince($schedule, $since, [CaptureSchedule::STATUS_QUEUED, CaptureSchedule::STATUS_RUNNING]) > 0;
  }

  /** @param list<string> $statuses Every status when empty. */
  public function countSince(CaptureSchedule $schedule, \DateTimeImmutable $since, array $statuses = []): int
  {
    $query = $this->createQueryBuilder('run')
      ->select('COUNT(run.id)')
      ->andWhere('run.schedule = :schedule')
      ->andWhere('run.queuedAt > :since')
      ->setParameter('schedule', $schedule)
      ->setParameter('since', $since);
    if ($statuses !== []) {
      $query->andWhere('run.status IN (:statuses)')->setParameter('statuses', $statuses);
    }

    return (int) $query->getQuery()->getSingleScalarResult();
  }
}
