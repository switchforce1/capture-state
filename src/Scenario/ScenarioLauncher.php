<?php

declare(strict_types=1);

namespace App\Scenario;

use App\Entity\Scenario;
use App\Entity\ScenarioRun;
use App\Entity\User;
use App\Journey\LaunchOutcome;
use App\Repository\ScenarioRunRepository;
use App\Scenario\Message\RunScenario;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Queues a run of a scenario for the worker: one at a time per scenario, and at
 * most limiter.scenario_run per user, since each run opens sites, captures
 * sources and, for journeys in plain language, bills their owner's key.
 */
final class ScenarioLauncher
{
  /** A run older than this no longer blocks the next one: its worker stopped. See ScenarioExecutor::MAX_SECONDS. */
  public const STALE_AFTER = '-1 hour';

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly ScenarioRunRepository $runs,
    private readonly MessageBusInterface $bus,
    private readonly ClockInterface $clock,
    #[Autowire(service: 'limiter.scenario_run')] private readonly RateLimiterFactoryInterface $limiter,
  ) {
  }

  /** @return array{LaunchOutcome, ?ScenarioRun} */
  public function launch(Scenario $scenario, User $user, string $locale): array
  {
    $now = $this->clock->now();
    if ($this->runs->hasActive($scenario, $now->modify(self::STALE_AFTER))) {
      return [LaunchOutcome::AlreadyActive, null];
    }
    if (!$this->limiter->create('user_'.$user->getId())->consume()->isAccepted()) {
      return [LaunchOutcome::LimitReached, null];
    }

    $run = new ScenarioRun($scenario, $user, $now, $locale);
    $this->entityManager->persist($run);
    $this->entityManager->flush();
    $this->bus->dispatch(new RunScenario((int) $run->getId()));

    return [LaunchOutcome::Queued, $run];
  }
}
