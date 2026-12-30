<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Scenario;
use App\Entity\ScenarioRun;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Runs are not covered by the capture_access SQL filter: always go through a
 * scenario that was loaded with it.
 *
 * @extends ServiceEntityRepository<ScenarioRun>
 */
class ScenarioRunRepository extends ServiceEntityRepository
{
  use FindsByUuid;

  public function __construct(ManagerRegistry $registry)
  {
    parent::__construct($registry, ScenarioRun::class);
  }

  /** @return list<ScenarioRun> Newest first. */
  public function latest(Scenario $scenario, int $limit): array
  {
    return $this->findBy(['scenario' => $scenario], ['queuedAt' => 'DESC', 'id' => 'DESC'], $limit);
  }

  /** Whether a run queued after $since is still waiting or in progress. */
  public function hasActive(Scenario $scenario, \DateTimeImmutable $since): bool
  {
    return (int) $this->createQueryBuilder('run')
      ->select('COUNT(run.id)')
      ->andWhere('run.scenario = :scenario')
      ->andWhere('run.queuedAt > :since')
      ->andWhere('run.status IN (:statuses)')
      ->setParameter('scenario', $scenario)
      ->setParameter('since', $since)
      ->setParameter('statuses', [ScenarioRun::STATUS_QUEUED, ScenarioRun::STATUS_RUNNING])
      ->getQuery()
      ->getSingleScalarResult() > 0;
  }

  /** The runs started by the user that are in progress since $since, see BrowserSlots. */
  public function countRunningStartedBy(User $user, \DateTimeImmutable $since): int
  {
    return (int) $this->createQueryBuilder('run')
      ->select('COUNT(run.id)')
      ->andWhere('run.startedBy = :user')
      ->andWhere('run.status = :running')
      ->andWhere('run.startedAt > :since')
      ->setParameter('user', $user)
      ->setParameter('running', ScenarioRun::STATUS_RUNNING)
      ->setParameter('since', $since)
      ->getQuery()
      ->getSingleScalarResult();
  }

  /** Deletes the runs of the scenario after the $keep newest. Their tests and captures stay. */
  public function prune(Scenario $scenario, int $keep): void
  {
    $ids = $this->createQueryBuilder('run')
      ->select('run.id')
      ->andWhere('run.scenario = :scenario')
      ->setParameter('scenario', $scenario)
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
