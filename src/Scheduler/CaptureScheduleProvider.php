<?php

declare(strict_types=1);

namespace App\Scheduler;

use App\Scheduler\Message\DispatchDueSchedules;
use App\Scheduler\Message\PurgeExpiredCaptures;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * One tick per minute, and the purge of the captures past their retention every night.
 * The schedules themselves live in the database, so
 * users can add or change them without restarting the worker:
 * php bin/console messenger:consume scheduler_default async
 */
#[AsSchedule('default')]
final class CaptureScheduleProvider implements ScheduleProviderInterface
{
  public const PURGE_CRON = '17 3 * * *';

  private ?Schedule $schedule = null;

  public function getSchedule(): Schedule
  {
    return $this->schedule ??= new Schedule()
      ->add(RecurringMessage::every('1 minute', new DispatchDueSchedules()))
      // At night, away from the hours schedules are usually set on.
      ->add(RecurringMessage::cron(self::PURGE_CRON, new PurgeExpiredCaptures()));
  }
}
