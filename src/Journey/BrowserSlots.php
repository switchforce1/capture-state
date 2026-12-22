<?php

declare(strict_types=1);

namespace App\Journey;

use App\Entity\ScenarioRun;
use App\Entity\User;
use App\Entity\WebJourneyRun;
use App\Scenario\ScenarioLauncher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * At most MAX_PER_USER journey tests and scenario runs going at once per user, whatever the number
 * of browser workers: one user cannot take every browser while the others wait. A message that finds
 * no free slot goes back to its queue for later; its run stays queued meanwhile.
 */
final class BrowserSlots
{
  public const MAX_PER_USER = 2;
  /** How long a message without a slot waits before it tries again. */
  public const RETRY_DELAY_MS = 30_000;
  /** The first key of the PostgreSQL advisory lock, the user's id being the second. */
  private const LOCK_SPACE = 1_129_535_298;

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly MessageBusInterface $bus,
    private readonly ClockInterface $clock,
  ) {
  }

  /**
   * Calls $occupy, which starts the run, when the user has a free slot. The count and the start are made
   * under a lock per user and committed together, so that two workers cannot both take the last slot.
   * A run nobody started (a deleted user) is not limited.
   *
   * @param callable(): void $occupy
   */
  public function claim(?User $user, callable $occupy): bool
  {
    if ($user?->getId() === null) {
      $occupy();
      $this->entityManager->flush();

      return true;
    }

    return $this->entityManager->wrapInTransaction(function () use ($user, $occupy): bool {
      $this->entityManager->getConnection()->executeQuery('SELECT pg_advisory_xact_lock(?, ?)', [self::LOCK_SPACE, $user->getId()]);
      if ($this->running($user) >= self::MAX_PER_USER) {
        return false;
      }
      $occupy();
      $this->entityManager->flush();

      return true;
    });
  }

  /**
   * Sends the message back to its queue, to try again in RETRY_DELAY_MS.
   *
   * @param list<\Symfony\Component\Messenger\Stamp\StampInterface> $stamps
   */
  public function postpone(object $message, array $stamps = []): void
  {
    $this->bus->dispatch($message, [new DelayStamp(self::RETRY_DELAY_MS), ...$stamps]);
  }

  /**
   * The user's journey tests and scenario runs going on. The tests of a scenario's steps run within
   * their scenario's slot; a run older than its launcher's staleness lost its worker and no longer counts.
   */
  private function running(User $user): int
  {
    $now = $this->clock->now();
    $journeys = (int) $this->entityManager->createQueryBuilder()
      ->select('COUNT(run.id)')
      ->from(WebJourneyRun::class, 'run')
      ->andWhere('run.startedBy = :user')
      ->andWhere('run.status = :running')
      ->andWhere('run.scenarioRun IS NULL')
      ->andWhere('run.startedAt > :since')
      ->setParameter('user', $user)
      ->setParameter('running', WebJourneyRun::STATUS_RUNNING)
      ->setParameter('since', $now->modify(JourneyLauncher::STALE_AFTER))
      ->getQuery()
      ->getSingleScalarResult();
    $scenarios = (int) $this->entityManager->createQueryBuilder()
      ->select('COUNT(run.id)')
      ->from(ScenarioRun::class, 'run')
      ->andWhere('run.startedBy = :user')
      ->andWhere('run.status = :running')
      ->andWhere('run.startedAt > :since')
      ->setParameter('user', $user)
      ->setParameter('running', ScenarioRun::STATUS_RUNNING)
      ->setParameter('since', $now->modify(ScenarioLauncher::STALE_AFTER))
      ->getQuery()
      ->getSingleScalarResult();

    return $journeys + $scenarios;
  }
}
