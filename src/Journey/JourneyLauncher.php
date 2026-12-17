<?php

declare(strict_types=1);

namespace App\Journey;

use App\Entity\User;
use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use App\Journey\Message\RunWebJourney;
use App\Repository\WebJourneyRunRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Queues a test of a journey for the worker: one at a time per journey, and at
 * most limiter.journey_run per user, since each test opens the site and, in AI
 * mode, bills the owner's key.
 */
final class JourneyLauncher
{
  /** A run older than this no longer blocks the next one: its worker stopped. */
  private const STALE_AFTER = '-15 minutes';

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly WebJourneyRunRepository $runs,
    private readonly MessageBusInterface $bus,
    private readonly ClockInterface $clock,
    #[Autowire(service: 'limiter.journey_run')] private readonly RateLimiterFactoryInterface $limiter,
  ) {
  }

  /** @return array{LaunchOutcome, ?WebJourneyRun} */
  public function launch(WebJourney $journey, User $user, string $locale): array
  {
    $now = $this->clock->now();
    if ($this->runs->hasActive($journey, $now->modify(self::STALE_AFTER))) {
      return [LaunchOutcome::AlreadyActive, null];
    }
    if (!$this->limiter->create('user_'.$user->getId())->consume()->isAccepted()) {
      return [LaunchOutcome::LimitReached, null];
    }

    $run = new WebJourneyRun($journey, $user, $now, $locale);
    $this->entityManager->persist($run);
    $this->entityManager->flush();
    $this->bus->dispatch(new RunWebJourney((int) $run->getId()));

    return [LaunchOutcome::Queued, $run];
  }
}
