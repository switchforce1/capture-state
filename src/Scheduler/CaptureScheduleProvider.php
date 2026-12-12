<?php

declare(strict_types=1);

namespace App\Scheduler;

use App\Scheduler\Message\DispatchDueSchedules;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * One tick per minute. The schedules themselves live in the database, so
 * users can add or change them without restarting the worker:
 * php bin/console messenger:consume scheduler_default async
 */
#[AsSchedule('default')]
final class CaptureScheduleProvider implements ScheduleProviderInterface
{
  private ?Schedule $schedule = null;

  public function getSchedule(): Schedule
  {
    return $this->schedule ??= new Schedule()
      ->add(RecurringMessage::every('1 minute', new DispatchDueSchedules()));
  }
}
