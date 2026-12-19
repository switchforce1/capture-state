<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduler;

use App\Scheduler\CaptureScheduleProvider;
use App\Scheduler\Message\DispatchDueSchedules;
use App\Scheduler\Message\PurgeExpiredCaptures;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Tests\Support\UnitTester;

final class CaptureScheduleProviderCest
{
  public function ticksEveryMinuteAndPurgesEveryNight(UnitTester $I): void
  {
    $messages = [];
    foreach ((new CaptureScheduleProvider())->getSchedule()->getRecurringMessages() as $recurring) {
      /** @var RecurringMessage $recurring */
      foreach ($recurring->getMessages(new MessageContext('default', 'id', $recurring->getTrigger(), new \DateTimeImmutable())) as $message) {
        $messages[$message::class] = (string) $recurring->getTrigger();
      }
    }

    $I->assertArrayHasKey(DispatchDueSchedules::class, $messages);
    $I->assertStringContainsString(CaptureScheduleProvider::PURGE_CRON, $messages[PurgeExpiredCaptures::class]);
  }
}
