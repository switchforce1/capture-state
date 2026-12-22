<?php

declare(strict_types=1);

namespace App\Scheduler;

use App\Notification\Message\SendDigests;
use App\Repository\NotificationChannelRepository;
use App\Scheduler\Message\DispatchDueSchedules;
use App\Scheduler\Message\PurgeExpiredCaptures;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * One tick per minute, the purge of the captures past their retention every night, and the
 * digests of the notification channels in the morning.
 * The schedules themselves live in the database, so
 * users can add or change them without restarting the worker:
 * php bin/console messenger:consume scheduler_default captures
 * A single worker consumes scheduler_default: two would tick twice.
 */
#[AsSchedule('default')]
final class CaptureScheduleProvider implements ScheduleProviderInterface
{
  public const PURGE_CRON = '17 3 * * *';
  /** The digests of the e-mail channels: every morning, and on Monday for the week. */
  public const DAILY_DIGEST_CRON = '0 7 * * *';
  public const WEEKLY_DIGEST_CRON = '5 7 * * 1';

  private ?Schedule $schedule = null;

  public function getSchedule(): Schedule
  {
    return $this->schedule ??= new Schedule()
      ->add(RecurringMessage::every('1 minute', new DispatchDueSchedules()))
      // At night, away from the hours schedules are usually set on.
      ->add(RecurringMessage::cron(self::PURGE_CRON, new PurgeExpiredCaptures()))
      ->add(RecurringMessage::cron(self::DAILY_DIGEST_CRON, new SendDigests(NotificationChannelRepository::DIGEST_DAILY)))
      ->add(RecurringMessage::cron(self::WEEKLY_DIGEST_CRON, new SendDigests(NotificationChannelRepository::DIGEST_WEEKLY)));
  }
}
