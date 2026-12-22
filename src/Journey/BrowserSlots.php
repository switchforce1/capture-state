<?php

declare(strict_types=1);

namespace App\Journey;

use App\Entity\User;
use App\Repository\ScenarioRunRepository;
use App\Repository\WebJourneyRunRepository;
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

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly WebJourneyRunRepository $journeyRuns,
    private readonly ScenarioRunRepository $scenarioRuns,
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
      $this->journeyRuns->lockBrowserSlotsOf($user);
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

    return $this->journeyRuns->countRunningStartedBy($user, $now->modify(JourneyLauncher::STALE_AFTER))
      + $this->scenarioRuns->countRunningStartedBy($user, $now->modify(ScenarioLauncher::STALE_AFTER));
  }
}
