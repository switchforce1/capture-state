<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Runs are not covered by the capture_access SQL filter: always go through a
 * journey that was loaded with it.
 *
 * @extends ServiceEntityRepository<WebJourneyRun>
 */
class WebJourneyRunRepository extends ServiceEntityRepository
{
  public function __construct(ManagerRegistry $registry)
  {
    parent::__construct($registry, WebJourneyRun::class);
  }

  /** @return list<WebJourneyRun> Newest first. */
  public function latest(WebJourney $journey, int $limit): array
  {
    return $this->findBy(['journey' => $journey], ['queuedAt' => 'DESC', 'id' => 'DESC'], $limit);
  }

  public function findOfJourney(WebJourney $journey, int $id): ?WebJourneyRun
  {
    return $this->findOneBy(['journey' => $journey, 'id' => $id]);
  }

  /** Whether a run queued after $since is still waiting or in progress. */
  public function hasActive(WebJourney $journey, \DateTimeImmutable $since): bool
  {
    return (int) $this->createQueryBuilder('run')
      ->select('COUNT(run.id)')
      ->andWhere('run.journey = :journey')
      ->andWhere('run.queuedAt > :since')
      ->andWhere('run.status IN (:statuses)')
      ->setParameter('journey', $journey)
      ->setParameter('since', $since)
      ->setParameter('statuses', [WebJourneyRun::STATUS_QUEUED, WebJourneyRun::STATUS_RUNNING])
      ->getQuery()
      ->getSingleScalarResult() > 0;
  }

  /** Deletes the runs of the journey after the $keep newest, their screenshots with them. */
  public function prune(WebJourney $journey, int $keep): void
  {
    $ids = $this->createQueryBuilder('run')
      ->select('run.id')
      ->andWhere('run.journey = :journey')
      ->setParameter('journey', $journey)
      ->orderBy('run.queuedAt', 'DESC')
      ->addOrderBy('run.id', 'DESC')
      ->setFirstResult($keep)
      ->setMaxResults(1000)
      ->getQuery()
      ->getSingleColumnResult();
    if ($ids !== []) {
      $this->createQueryBuilder('run')->delete()->where('run.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
    }
  }
}
