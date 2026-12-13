<?php

declare(strict_types=1);

namespace Tests\Unit\Entity;

use App\Entity\CaptureSchedule;
use App\Entity\SourceGroup;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Tests\Support\UnitTester;

final class CaptureScheduleCest
{
  public function plansTheNextRunInTheScheduleTimeZone(UnitTester $I): void
  {
    $schedule = new CaptureSchedule()
      ->setCronExpression('30 8 * * *')
      ->setTimezone('America/New_York');

    // 12:00 UTC is 07:00 in New York (winter): the next 08:30 there is 13:30 UTC the same day.
    $schedule->planNextRun(new \DateTimeImmutable('2026-12-12 12:00:00', new \DateTimeZone('UTC')));

    $I->assertSame(
      '2026-12-12T13:30:00+00:00',
      $schedule->getNextRunAt()->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
    );
  }

  public function plansStrictlyAfterNowAndKnowsWhenItIsDue(UnitTester $I): void
  {
    $now = new \DateTimeImmutable('2026-12-12 10:00:00');
    $schedule = new CaptureSchedule()->setCronExpression('@hourly')->setTimezone(date_default_timezone_get());

    $schedule->planNextRun($now);

    $I->assertEquals(new \DateTimeImmutable('2026-12-12 11:00:00'), $schedule->getNextRunAt());
    $I->assertFalse($schedule->isDue($now));
    $I->assertTrue($schedule->isDue(new \DateTimeImmutable('2026-12-12 11:00:00')));
  }

  public function disabledScheduleHasNoNextRun(UnitTester $I): void
  {
    $schedule = new CaptureSchedule()->setCronExpression('@daily');
    $schedule->planNextRun();
    $I->assertNotNull($schedule->getNextRunAt());

    $schedule->setEnabled(false)->planNextRun();

    $I->assertNull($schedule->getNextRunAt());
    $I->assertFalse($schedule->isDue(new \DateTimeImmutable('+1 year')));
  }

  public function recordsTheOutcomeOfARun(UnitTester $I): void
  {
    $at = new \DateTimeImmutable('2026-12-12 10:00:00');
    $schedule = new CaptureSchedule()->recordRun(CaptureSchedule::STATUS_PARTIAL, "2 captures\nSource down", null, $at);

    $I->assertSame($at, $schedule->getLastRunAt());
    $I->assertSame(CaptureSchedule::STATUS_PARTIAL, $schedule->getLastStatus());
    $I->assertSame("2 captures\nSource down", $schedule->getLastMessage());
  }

  public function rejectsInvalidOrTooFrequentExpressions(UnitTester $I): void
  {
    $validator = $this->validator();

    $I->assertSame(['error.schedule_invalid_cron'], $this->violations($validator, 'every hour'));
    $I->assertSame(['error.schedule_too_frequent'], $this->violations($validator, '* * * * *'));
    $I->assertSame(['error.schedule_too_frequent'], $this->violations($validator, '*/2 * * * *'));
    $I->assertSame(['error.schedule_too_frequent'], $this->violations($validator, '*/14 * * * *'));
    // Four runs in the hour, but grouped.
    $I->assertSame(['error.schedule_too_frequent'], $this->violations($validator, '0,1,2,3 * * * *'));
    // The short gap is across midnight.
    $I->assertSame(['error.schedule_too_frequent'], $this->violations($validator, '0,50 0,23 * * *'));
    $I->assertSame(['error.schedule_invalid_cron'], $this->violations($validator, '0 0 31 2 *'));
    $I->assertSame([], $this->violations($validator, '*/15 * * * *'));
    $I->assertSame([], $this->violations($validator, '0 8 1 * *'));
    $I->assertSame([], $this->violations($validator, '@weekly'));
  }

  private function validator(): ValidatorInterface
  {
    return Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
  }

  /** @return list<string> */
  private function violations(ValidatorInterface $validator, string $expression): array
  {
    $schedule = new CaptureSchedule()
      ->setName('Daily')
      ->setSourceGroup(new SourceGroup())
      ->setCronExpression($expression);

    $messages = [];
    foreach ($validator->validate($schedule) as $violation) {
      $messages[] = $violation->getMessageTemplate();
    }

    return $messages;
  }
}
