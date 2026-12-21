<?php

declare(strict_types=1);

namespace App\Factory;

use App\Entity\CaptureSchedule;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Repository\EnvironmentRepository;
use App\Repository\NotificationChannelRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Fills a new schedule with a draft of App\Ai\AiSchedulePlanner, for the wizard to show before
 * anything is saved. Each part is looked up again here: the target through the capture_access
 * filter, the environment among those the user sees, the channels among the user's own, so that
 * a draft never reaches what the user cannot choose.
 */
final class PlannedScheduleFactory
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly EnvironmentRepository $environments,
    private readonly NotificationChannelRepository $channels,
  ) {
  }

  /** @param array<string, mixed> $plan see AiSchedulePlanner::plan() */
  public function apply(CaptureSchedule $schedule, array $plan, User $user): CaptureSchedule
  {
    $schedule->setName((string) $plan['name']);
    if ($plan['target_type'] === CaptureSchedule::TARGET_SOURCE) {
      $source = $this->entityManager->getRepository(Source::class)->findOneBy(['id' => $plan['target_id']]);
      if ($source instanceof Source) {
        $schedule->setTargetType(CaptureSchedule::TARGET_SOURCE)->setSource($source);
      }
    } elseif ($plan['target_type'] === CaptureSchedule::TARGET_COLLECTION) {
      $group = $this->entityManager->getRepository(SourceGroup::class)->findOneBy(['id' => $plan['target_id']]);
      if ($group instanceof SourceGroup) {
        $schedule->setTargetType(CaptureSchedule::TARGET_COLLECTION)->setSourceGroup($group);
      }
    }
    if ($plan['environment_id'] !== null) {
      foreach ($this->environments->visible($user) as $environment) {
        if ($environment->getId() === $plan['environment_id']) {
          $schedule->setEnvironment($environment);
        }
      }
    }
    if ($plan['cron'] !== null) {
      $schedule->setCronExpression($plan['cron']);
    }
    $schedule->setTimezone($plan['timezone']);
    $schedule->setComparisonMode($plan['compare']);
    $schedule->setNotify($plan['notify']);
    $own = array_keys($this->channels->listFor((int) $user->getId()));
    $schedule->setChannelIds(array_values(array_intersect($plan['channel_ids'], $own)));
    $schedule->setChecks($plan['checks']);

    return $schedule;
  }
}
