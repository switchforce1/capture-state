<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Runs are not covered by the capture_access SQL filter: always go through a
 * journey that was loaded with it.
 *
 * @extends ServiceEntityRepository<WebJourneyRun>
 */
class WebJourneyRunRepository extends ServiceEntityRepository
{
  use FindsByUuid;

  /** The first key of the advisory lock of a user's browser slots, the user's id being the second. */
  private const BROWSER_SLOTS_LOCK = 1_129_535_298;

  public function __construct(ManagerRegistry $registry)
  {
    parent::__construct($registry, WebJourneyRun::class);
  }

  /** @return list<WebJourneyRun> Newest first. */
  public function latest(WebJourney $journey, int $limit): array
  {
    return $this->findBy(['journey' => $journey], ['queuedAt' => 'DESC', 'id' => 'DESC'], $limit);
  }

  public function findOfJourney(WebJourney $journey, string $uuid): ?WebJourneyRun
  {
    return $this->findOneBy(['journey' => $journey, 'uuid' => $uuid]);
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

  /**
   * The tests started by the user that are in progress since $since, without those of a scenario's steps,
   * which run within their scenario's slot: see BrowserSlots.
   */
  public function countRunningStartedBy(User $user, \DateTimeImmutable $since): int
  {
    return (int) $this->createQueryBuilder('run')
      ->select('COUNT(run.id)')
      ->andWhere('run.startedBy = :user')
      ->andWhere('run.status = :running')
      ->andWhere('run.scenarioRun IS NULL')
      ->andWhere('run.startedAt > :since')
      ->setParameter('user', $user)
      ->setParameter('running', WebJourneyRun::STATUS_RUNNING)
      ->setParameter('since', $since)
      ->getQuery()
      ->getSingleScalarResult();
  }

  /**
   * Takes, until the end of the current transaction, the PostgreSQL advisory lock of the user's browser slots
   * (journey tests and scenario runs): the workers count and start their runs one at a time.
   */
  public function lockBrowserSlotsOf(User $user): void
  {
    $this->getEntityManager()->getConnection()->executeQuery('SELECT pg_advisory_xact_lock(?, ?)', [self::BROWSER_SLOTS_LOCK, $user->getId()]);
  }

  /**
   * Asks the worker to stop an active run, in SQL so that the worker's own writes to the run
   * never undo it. A run still waiting is stopped at once, since no worker holds it yet;
   * a running one stops at the worker's next check, see JourneyRunner::run().
   *
   * @return bool false when the run was already over
   */
  public function requestStop(WebJourneyRun $run, \DateTimeImmutable $at): bool
  {
    $connection = $this->getEntityManager()->getConnection();
    $active = [WebJourneyRun::STATUS_QUEUED, WebJourneyRun::STATUS_RUNNING];
    $requested = $connection->executeStatement(
      'UPDATE web_journey_run SET stop_requested_at = COALESCE(stop_requested_at, :at) WHERE id = :id AND status IN (:active)',
      ['at' => $at, 'id' => $run->getId(), 'active' => $active],
      ['at' => Types::DATETIME_IMMUTABLE, 'id' => ParameterType::INTEGER, 'active' => ArrayParameterType::STRING],
    );
    $connection->executeStatement(
      'UPDATE web_journey_run SET status = :stopped, error = :error, finished_at = :at WHERE id = :id AND status = :queued',
      ['stopped' => WebJourneyRun::STATUS_STOPPED, 'error' => 'journey.error.stopped', 'at' => $at, 'id' => $run->getId(), 'queued' => WebJourneyRun::STATUS_QUEUED],
      ['at' => Types::DATETIME_IMMUTABLE, 'id' => ParameterType::INTEGER],
    );

    return $requested > 0;
  }

  /** Whether a user asked to stop the run, read from the database rather than from a loaded entity. */
  public function isStopRequested(int $id): bool
  {
    return $this->getEntityManager()->getConnection()
      ->fetchOne('SELECT 1 FROM web_journey_run WHERE id = ? AND stop_requested_at IS NOT NULL', [$id], [ParameterType::INTEGER]) !== false;
  }

  /**
   * Deletes the runs of the journey after the $keep newest, their screenshots with them.
   * The reference test (WebJourney::getReferenceRun()) stays, whatever its age, and counts in $keep.
   */
  public function prune(WebJourney $journey, int $keep): void
  {
    $reference = $journey->getReferenceRun()?->getId();
    $query = $this->createQueryBuilder('run')
      ->select('run.id')
      ->andWhere('run.journey = :journey')
      ->setParameter('journey', $journey)
      ->orderBy('run.queuedAt', 'DESC')
      ->addOrderBy('run.id', 'DESC')
      ->setFirstResult(max(0, $reference === null ? $keep : $keep - 1))
      ->setMaxResults(1000);
    if ($reference !== null) {
      $query->andWhere('run.id <> :reference')->setParameter('reference', $reference);
    }
    $ids = $query->getQuery()->getSingleColumnResult();
    if ($ids !== []) {
      $this->createQueryBuilder('run')->delete()->where('run.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
    }
  }

  /** The latest passed test of the journey before this one that has screenshots: what it is compared with by default. */
  public function latestPassedBefore(WebJourneyRun $run): ?WebJourneyRun
  {
    $candidates = $this->createQueryBuilder('run')
      ->andWhere('run.journey = :journey')
      ->andWhere('run.status = :passed')
      ->andWhere('run.id <> :run')
      ->andWhere('run.queuedAt <= :queuedAt')
      ->setParameter('journey', $run->getJourney())
      ->setParameter('passed', WebJourneyRun::STATUS_PASSED)
      ->setParameter('run', $run->getId())
      ->setParameter('queuedAt', $run->getQueuedAt())
      ->orderBy('run.queuedAt', 'DESC')
      ->addOrderBy('run.id', 'DESC')
      ->setMaxResults(20)
      ->getQuery()
      ->getResult();
    foreach ($candidates as $candidate) {
      if ($candidate->hasScreenshots()) {
        return $candidate;
      }
    }

    return null;
  }
}
