<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduler;

use App\Ai\ScheduledAnalysis;
use App\Builder\ComparisonBuilder;
use App\Builder\SnapshotBuilder;
use App\Builder\SourceGroupCaptureBuilder;
use App\Builder\SourceGroupComparisonBuilder;
use App\Check\ScheduleChecker;
use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Factory\ComparisonFactory;
use App\Formatter\SourceGroupSnapshotFormatter;
use App\Notification\ScheduleRunNotifier;
use App\Repository\SnapshotRepository;
use App\Repository\SourceGroupSnapshotRepository;
use App\Scheduler\Handler\RunCaptureScheduleHandler;
use App\Scheduler\Message\RunCaptureSchedule;
use Codeception\Stub;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\IdentityTranslator;
use Tests\Support\UnitTester;

final class RunCaptureScheduleHandlerCest
{
  public function comparesTheCapturesOfTwoSources(UnitTester $I): void
  {
    [$source, $other] = $this->sources();

    $run = $this->run($source, $other, ['Production' => '{"version": 1, "name": "api"}', 'Staging' => '{"version": 2, "name": "api"}']);

    $I->assertSame(CaptureSchedule::STATUS_SUCCESS, $run->getStatus(), (string) $run->getMessage());
    $comparison = $run->getComparison();
    $I->assertSame($source, $comparison->getSource());
    $I->assertSame([$source, $other], [$comparison->getSnapshot1()->getSource(), $comparison->getSnapshot2()->getSource()]);
    $I->assertSame($comparison->getSnapshot1(), $run->getSnapshot());
    $I->assertSame('{"snapshot1":{"version":1},"snapshot2":{"version":2}}', $comparison->getMainData());
    $I->assertStringContainsString('Production / Staging', $comparison->getReason());
    $I->assertLessThanOrEqual(255, mb_strlen($comparison->getReason()));
  }

  public function keepsTheOnlyCaptureWhenTheOtherSourceFails(UnitTester $I): void
  {
    foreach (['Production', 'Staging'] as $captured) {
      [$source, $other] = $this->sources();

      $run = $this->run($source, $other, [$captured => '{}']);

      $I->assertSame(CaptureSchedule::STATUS_PARTIAL, $run->getStatus());
      $I->assertSame($captured, $run->getSnapshot()->getSource()->getLabel());
      $I->assertNull($run->getComparison());
      $I->assertStringContainsString('schedule.compared_source_not_captured', $run->getMessage());
    }
  }

  public function reportsADeletedComparedSource(UnitTester $I): void
  {
    [$source] = $this->sources();

    $run = $this->run($source, null, ['Production' => '{}']);

    $I->assertSame(CaptureSchedule::STATUS_PARTIAL, $run->getStatus());
    $I->assertStringContainsString('schedule.compared_source_deleted', $run->getMessage());
  }

  /** @return array{Source, Source} */
  private function sources(): array
  {
    return [new Source()->setLabel('Production'), new Source()->setLabel('Staging')];
  }

  /** @param array<string, string> $contents by source label; the other sources cannot be captured */
  private function run(Source $source, ?Source $other, array $contents): CaptureScheduleRun
  {
    $schedule = new CaptureSchedule()
      ->setName(str_repeat('n', 200))
      ->setTargetType(CaptureSchedule::TARGET_SOURCE)
      ->setSource($source)
      ->setComparisonMode(CaptureSchedule::COMPARE_SOURCE)
      ->setComparedSource($other);
    new \ReflectionProperty(CaptureSchedule::class, 'id')->setValue($schedule, 1);
    $run = new CaptureScheduleRun($schedule, true, new \DateTimeImmutable());
    $translator = new IdentityTranslator();
    $snapshotBuilder = Stub::make(SnapshotBuilder::class, [
      'buildSnapshot' => static fn (Source $source): ?Snapshot => isset($contents[$source->getLabel()])
        ? new Snapshot()->setSource($source)->setRawData($contents[$source->getLabel()])
        : null,
    ]);
    // Final services this schedule does not use: no rule, no analysis, no owner.
    $unused = static fn (string $class): object => new \ReflectionClass($class)->newInstanceWithoutConstructor();

    $handler = new RunCaptureScheduleHandler(
      Stub::makeEmpty(EntityManagerInterface::class, [
        'find' => static fn (string $class): object => $class === CaptureSchedule::class ? $schedule : $run,
        'isOpen' => true,
      ]),
      new SourceGroupCaptureBuilder($snapshotBuilder, $translator),
      new SourceGroupComparisonBuilder(new ComparisonBuilder(), Stub::make(SourceGroupSnapshotFormatter::class), new ComparisonFactory()),
      Stub::make(SourceGroupSnapshotRepository::class),
      Stub::make(SnapshotRepository::class),
      new MockClock(),
      new NullLogger(),
      $translator,
      $unused(ScheduleChecker::class),
      $unused(ScheduledAnalysis::class),
      $unused(ScheduleRunNotifier::class),
    );
    $handler(new RunCaptureSchedule(1, true, 1));

    return $run;
  }
}
