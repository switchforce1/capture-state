<?php

declare(strict_types=1);

namespace Tests\Unit\Entity;

use App\Entity\CaptureSchedule;
use App\Entity\Environment;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupSnapshot;
use App\Entity\WebJourney;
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

  public function requiresATargetAndAMatchingReference(UnitTester $I): void
  {
    $source = new Source();
    $capture = static fn (Source $source): Snapshot => new Snapshot()->setSource($source);
    $check = function (CaptureSchedule $schedule): array {
      $messages = [];
      foreach ($this->validator()->validate($schedule->setName('Daily')) as $violation) {
        $messages[$violation->getPropertyPath()] = $violation->getMessageTemplate();
      }

      return $messages;
    };
    $single = static fn (): CaptureSchedule => new CaptureSchedule()
      ->setTargetType(CaptureSchedule::TARGET_SOURCE)
      ->setSource($source)
      ->setComparisonMode(CaptureSchedule::COMPARE_REFERENCE);

    $I->assertSame(['sourceGroup' => 'error.schedule_collection_required'], $check(new CaptureSchedule()->setSource($source)));
    $I->assertSame(['source' => 'error.schedule_source_required'], $check($single()->setSource(null)->setSourceGroup(new SourceGroup())));
    $I->assertSame(['referenceSnapshot' => 'error.schedule_reference_required'], $check($single()));
    $I->assertSame(['referenceSnapshot' => 'error.schedule_reference_mismatch'], $check($single()->setReferenceSnapshot($capture(new Source()))));
    $I->assertSame([], $check($single()->setReferenceSnapshot($capture($source))));
  }

  public function comparesTwoDifferentSources(UnitTester $I): void
  {
    $source = new Source();
    $other = new Source();
    $check = function (CaptureSchedule $schedule): array {
      $messages = [];
      foreach ($this->validator()->validate($schedule->setName('Daily')->setComparisonMode(CaptureSchedule::COMPARE_SOURCE)) as $violation) {
        $messages[$violation->getPropertyPath()] = $violation->getMessageTemplate();
      }

      return $messages;
    };
    $single = static fn (): CaptureSchedule => new CaptureSchedule()->setTargetType(CaptureSchedule::TARGET_SOURCE)->setSource($source);

    $I->assertSame(['comparisonMode' => 'error.schedule_compared_source_target'], $check(new CaptureSchedule()->setSourceGroup(new SourceGroup())->setComparedSource($other)));
    $I->assertSame(['comparedSource' => 'error.schedule_compared_source_required'], $check($single()));
    $I->assertSame(['comparedSource' => 'error.schedule_compared_source_same'], $check($single()->setComparedSource($source)));
    $schedule = $single()->setComparedSource($other);
    $I->assertSame([], $check($schedule));

    $I->assertSame($other, $schedule->normalize()->getComparedSource());
    $I->assertNull($schedule->setComparisonMode(CaptureSchedule::COMPARE_PREVIOUS)->normalize()->getComparedSource());
  }

  public function dropsWhatTheTargetAndComparisonDoNotUse(UnitTester $I): void
  {
    $source = new Source();
    $schedule = new CaptureSchedule()
      ->setTargetType(CaptureSchedule::TARGET_SOURCE)
      ->setSource($source)
      ->setSourceGroup(new SourceGroup())
      ->setReferenceGroupSnapshot(new SourceGroupSnapshot())
      ->setReferenceSnapshot(new Snapshot()->setSource($source))
      ->setComparisonMode(CaptureSchedule::COMPARE_REFERENCE)
      ->normalize();

    $I->assertNull($schedule->getSourceGroup());
    $I->assertNull($schedule->getReferenceGroupSnapshot());
    $I->assertNotNull($schedule->getReference());
    $I->assertNull($schedule->setComparisonMode(CaptureSchedule::COMPARE_PREVIOUS)->normalize()->getReference());
  }

  public function testsAJourneyWithoutTheCaptureSteps(UnitTester $I): void
  {
    $journey = new WebJourney();
    $check = function (CaptureSchedule $schedule): array {
      $messages = [];
      foreach ($this->validator()->validate($schedule->setName('Daily')) as $violation) {
        $messages[$violation->getPropertyPath()] = $violation->getMessageTemplate();
      }

      return $messages;
    };
    // What the capture steps hold when the target changes to a journey: unused, so neither checked nor kept.
    $schedule = static fn (): CaptureSchedule => new CaptureSchedule()
      ->setTargetType(CaptureSchedule::TARGET_JOURNEY)
      ->setSource(new Source())
      ->setSourceGroup(new SourceGroup())
      ->setComparisonMode(CaptureSchedule::COMPARE_REFERENCE)
      ->setAiAnalysis(true)
      ->setChecks([['kind' => 'ai', 'value' => ''], ['kind' => 'path', 'path' => '', 'operator' => 'equals', 'value' => 'x']]);

    $I->assertSame(['webJourney' => 'error.schedule_journey_required'], $check($schedule()));
    $I->assertSame([], $check($schedule()->setWebJourney($journey)));

    $normalized = $schedule()->setWebJourney($journey)->setAiConnectorId(3)->normalize();
    $I->assertSame($journey, $normalized->getWebJourney());
    $I->assertNull($normalized->getSource());
    $I->assertNull($normalized->getSourceGroup());
    $I->assertNull($normalized->getReference());
    $I->assertSame(CaptureSchedule::COMPARE_NONE, $normalized->getComparisonMode());
    $I->assertSame([], $normalized->getChecks());
    $I->assertFalse($normalized->isAiAnalysis());
    $I->assertNull($normalized->getAiConnectorId(), 'The journey uses its own connector.');

    $I->assertNull(new CaptureSchedule()->setSourceGroup(new SourceGroup())->setWebJourney($journey)->normalize()->getWebJourney());
  }

  public function validatesAiAndVerifications(UnitTester $I): void
  {
    $messages = function (CaptureSchedule $schedule): array {
      $found = [];
      foreach ($this->validator()->validate($schedule->setName('Daily')->setSourceGroup(new SourceGroup())) as $violation) {
        $found[$violation->getPropertyPath()] = $violation->getMessageTemplate();
      }

      return $found;
    };

    $I->assertSame([
      'aiAnalysis' => 'error.schedule_ai_needs_comparison',
      'aiConnectorId' => 'error.schedule_ai_connector_required',
    ], $messages(new CaptureSchedule()->setComparisonMode(CaptureSchedule::COMPARE_NONE)->setAiAnalysis(true)));
    $I->assertSame([
      'aiConnectorId' => 'error.schedule_ai_connector_required',
      'checks[1].value' => 'error.check_value_required',
    ], $messages(new CaptureSchedule()->setChecks([
      ['kind' => 'ai', 'value' => 'Prix positifs'],
      ['kind' => 'path', 'path' => 'data.total', 'operator' => 'gte', 'value' => ''],
      ['kind' => 'path', 'path' => '', 'value' => ''],
    ])));
    $I->assertCount(2, new CaptureSchedule()->setChecks([['path' => 'a', 'operator' => 'exists'], ['kind' => 'ai', 'value' => 'x'], []])->getChecks());

    $schedule = new CaptureSchedule()
      ->setComparisonMode(CaptureSchedule::COMPARE_NONE)
      ->setAiAnalysis(true)
      ->setAiConnectorId(3)
      ->normalize();
    $I->assertFalse($schedule->isAiAnalysis());
    $I->assertNull($schedule->getAiConnectorId(), 'The connector goes when nothing uses the AI.');
    $I->assertSame([], $messages(new CaptureSchedule()->setChecks([['kind' => 'ai', 'value' => 'Prix positifs', 'connector' => 4]])), 'A rule with its own connector needs none on the schedule.');
    $I->assertSame(
      ['checks[0].value' => 'error.check_ai_rule_required'],
      $messages(new CaptureSchedule()->setChecks([['kind' => 'ai', 'value' => ' ', 'connector' => 4], ['kind' => 'path', 'path' => '', 'value' => '']])),
      'An AI rule without text is reported, an untouched new row is dropped.',
    );
    $I->assertSame(
      ['checks[0].value' => 'error.check_js_code_required', 'checks[1].path' => 'error.check_header_required'],
      $messages(new CaptureSchedule()->setChecks([['kind' => 'js', 'value' => ' '], ['kind' => 'path', 'target' => 'header', 'operator' => 'exists']])),
    );
    $own = new CaptureSchedule()
      ->setChecks([['kind' => 'ai', 'value' => 'Prix positifs', 'connector' => 4], ['kind' => 'js', 'value' => 'return true;']])
      ->setAiConnectorId(3)
      ->normalize();
    $I->assertTrue($own->usesAi());
    $I->assertNull($own->getAiConnectorId(), 'The schedule connector goes when every AI rule has its own.');
  }

  public function readsRulesSavedBeforeTargets(UnitTester $I): void
  {
    $schedule = new CaptureSchedule();
    new \ReflectionProperty(CaptureSchedule::class, 'checks')->setValue($schedule, [
      ['kind' => 'path', 'path' => 'data.total', 'operator' => 'gte', 'value' => '1'],
      ['kind' => 'ai', 'path' => null, 'operator' => null, 'value' => 'Prix positifs'],
    ]);

    $I->assertSame([
      ['kind' => 'path', 'target' => 'content', 'path' => 'data.total', 'operator' => 'gte', 'value' => '1', 'connector' => null],
      ['kind' => 'ai', 'target' => null, 'path' => null, 'operator' => null, 'value' => 'Prix positifs', 'connector' => null],
    ], $schedule->getChecks());
  }

  public function comparesTwoEnvironmentsOfItsCollection(UnitTester $I): void
  {
    $group = new SourceGroup()->setName('Shop');
    $staging = new Environment()->setName('staging');
    $prod = new Environment()->setName('prod');
    $group->addEnvironment($staging)->addEnvironment($prod);
    $messages = static function (CaptureSchedule $schedule) use (&$validator): array {
      $schedule->normalize();

      return array_values(array_unique(array_map(
        static fn ($violation): string => $violation->getMessageTemplate(),
        iterator_to_array(Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($schedule)),
      )));
    };
    $schedule = static fn (): CaptureSchedule => new CaptureSchedule()
      ->setName('Release')
      ->setCronExpression('0 6 * * *')
      ->setSourceGroup($group)
      ->setComparisonMode(CaptureSchedule::COMPARE_ENVIRONMENT);

    $I->assertSame(['error.schedule_compared_environment_required'], $messages($schedule()));
    // Against the default environment, the first one.
    $I->assertSame(['error.schedule_compared_environment_same'], $messages($schedule()->setComparedEnvironment($staging)));
    $I->assertSame([], $messages($schedule()->setComparedEnvironment($prod)));
    $I->assertSame(['error.schedule_environment_mismatch'], $messages($schedule()->setComparedEnvironment(new Environment()->setName('prod')->setSourceGroup(new SourceGroup()))));
    $I->assertSame(['error.schedule_environment_mismatch'], $messages($schedule()->setEnvironment(new Environment()->setName('x')->setSourceGroup(new SourceGroup()))->setComparedEnvironment($prod)));

    // Another mode forgets the compared environment.
    $other = $schedule()->setComparedEnvironment($prod)->setComparisonMode(CaptureSchedule::COMPARE_PREVIOUS);
    $other->normalize();
    $I->assertNull($other->getComparedEnvironment());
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

  public function notifiesTheOwnerAsAsked(UnitTester $I): void
  {
    $schedule = new CaptureSchedule();
    $I->assertSame(CaptureSchedule::NOTIFY_ALWAYS, $schedule->getNotify(), 'Every run is reported by default.');
    $statuses = [CaptureSchedule::STATUS_SUCCESS, CaptureSchedule::STATUS_PARTIAL, CaptureSchedule::STATUS_FAILED, CaptureSchedule::STATUS_CHECKS_FAILED, CaptureSchedule::STATUS_CANCELLED];
    foreach ([
      CaptureSchedule::NOTIFY_ALWAYS => [true, true, true, true, true],
      CaptureSchedule::NOTIFY_PROBLEMS => [false, true, true, true, true],
      CaptureSchedule::NOTIFY_CHANGES => [false, true, true, true, true],
      CaptureSchedule::NOTIFY_NEVER => [false, false, false, false, false],
    ] as $notify => $expected) {
      $schedule->setNotify($notify);
      $I->assertSame($expected, array_map($schedule->notifiesOf(...), $statuses), $notify);
    }
    // A significant difference is reported by "changes" only, even after a successful run.
    foreach ([CaptureSchedule::NOTIFY_ALWAYS => true, CaptureSchedule::NOTIFY_PROBLEMS => false, CaptureSchedule::NOTIFY_CHANGES => true, CaptureSchedule::NOTIFY_NEVER => false] as $notify => $expected) {
      $I->assertSame($expected, $schedule->setNotify($notify)->notifiesOf(CaptureSchedule::STATUS_SUCCESS, 2), $notify);
    }
  }
}
