<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduler;

use App\Ai\Message\AnalyzeScheduleRun;
use App\Ai\ScheduledAnalysis;
use App\Builder\ComparisonBuilder;
use App\Builder\SnapshotBuilder;
use App\Builder\SourceGroupCaptureBuilder;
use App\Builder\SourceGroupComparisonBuilder;
use App\Check\ScheduleChecker;
use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Environment;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceType;
use App\Entity\Organization;
use App\Entity\User;
use App\Organization\OrganizationRoles;
use App\Permission\Permissions;
use App\Permission\Scope;
use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use App\Factory\ComparisonFactory;
use App\Formatter\SourceGroupSnapshotFormatter;
use App\Journey\BrowserSlots;
use App\Journey\JourneyAgent;
use App\Journey\JourneyRunner;
use App\Journey\JourneyTester;
use App\Notification\ScheduleRunNotifier;
use App\Repository\AiConnectorRepository;
use App\Repository\SnapshotRepository;
use App\Repository\SourceGroupSnapshotRepository;
use App\Repository\ScenarioRunRepository;
use App\Repository\WebJourneyRunRepository;
use App\Scenario\ScenarioExecutor;
use App\Repository\WebJourneyScreenshotRepository;
use App\Ai\ConnectorVault;
use App\Scheduler\Handler\RunCaptureScheduleHandler;
use App\Scheduler\Message\RunCaptureSchedule;
use App\Scheduler\ScheduleRunFinisher;
use Codeception\Stub;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\IdentityTranslator;
use Tests\Support\UnitTester;

final class RunCaptureScheduleHandlerCest
{
  /** @var list<Envelope> the messages the handler dispatched */
  private array $sent = [];

  public function _before(): void
  {
    $this->sent = [];
  }

  public function leavesTheAnalysesToTheAiWorker(UnitTester $I): void
  {
    [$source, $other] = $this->sources();
    $schedule = new CaptureSchedule()
      ->setName('Nightly')
      ->setTargetType(CaptureSchedule::TARGET_SOURCE)
      ->setSource($source)
      ->setComparisonMode(CaptureSchedule::COMPARE_SOURCE)
      ->setComparedSource($other)
      ->setAiAnalysis(true);
    $contents = ['Production' => '{"version": 1}', 'Staging' => '{"version": 2}'];

    $run = $this->handle($schedule, static fn (Source $source): Snapshot => new Snapshot()->setSource($source)->setRawData($contents[$source->getLabel()]));

    // The run waits for its analyses, holding what it captured and compared.
    $I->assertSame(CaptureSchedule::STATUS_RUNNING, $run->getStatus());
    $I->assertNull($run->getFinishedAt());
    $I->assertNotNull($run->getComparison());
    $I->assertSame($run->getComparison()->getSnapshot1(), $run->getSnapshot());
    $I->assertSame(1, $run->getChangedComparisons());
    $I->assertCount(1, $this->sent);
    $message = $this->sent[0]->getMessage();
    $I->assertInstanceOf(AnalyzeScheduleRun::class, $message);
    $I->assertSame([2, 1, []], [$message->captured, $message->compared, $message->errors]);
    $I->assertCount(1, $message->comparisonIds);
  }

  public function postponesAJourneyWithoutAFreeBrowserSlot(UnitTester $I): void
  {
    $owner = new User('owner@example.test');
    new \ReflectionProperty(User::class, 'id')->setValue($owner, 7);
    $persisted = [];
    // The owner's slots are all taken: the claim gives up without starting anything.
    [$run, $schedule] = $this->journeyRun(false, $persisted, $owner, slotFree: false);

    $I->assertSame(CaptureSchedule::STATUS_QUEUED, $run->getStatus());
    $I->assertNull($run->getStartedAt());
    $I->assertNull($run->getJourneyRun());
    $I->assertSame([], $persisted);
    $I->assertCount(1, $this->sent);
    $I->assertInstanceOf(RunCaptureSchedule::class, $this->sent[0]->getMessage());
    $I->assertSame(['browser'], $this->sent[0]->last(TransportNamesStamp::class)?->getTransportNames());
    $I->assertSame(BrowserSlots::RETRY_DELAY_MS, $this->sent[0]->last(DelayStamp::class)?->getDelay());
  }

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

  public function comparesASourceInTwoEnvironments(UnitTester $I): void
  {
    $group = new SourceGroup()->setName('Shop');
    $staging = new Environment()->setName('staging');
    $prod = new Environment()->setName('prod');
    $group->setDefaultEnvironment($staging);
    $source = new Source()->setLabel('Orders')->setUrl('{{baseUrl}}/orders');
    $group->addSource($source);
    $schedule = new CaptureSchedule()
      ->setName('Release')
      ->setTargetType(CaptureSchedule::TARGET_SOURCE)
      ->setSource($source)
      ->setEnvironment($prod)
      ->setComparisonMode(CaptureSchedule::COMPARE_ENVIRONMENT)
      ->setComparedEnvironment($staging);
    $I->assertTrue($schedule->comparesEnvironments());

    $captured = [];
    $run = $this->handle($schedule, static function (Source $source, ?string $cookies = null, ?Environment $environment = null) use (&$captured): Snapshot {
      $captured[] = $environment?->getName();

      return new Snapshot()->setSource($source)->setEnvironment($environment)->setRawData(sprintf('{"env": "%s"}', $environment?->getName()));
    });

    $I->assertSame(CaptureSchedule::STATUS_SUCCESS, $run->getStatus(), (string) $run->getMessage());
    // The schedule's environment first, the compared one second.
    $I->assertSame(['prod', 'staging'], $captured);
    $comparison = $run->getComparison();
    $I->assertSame(['prod', 'staging'], [$comparison->getSnapshot1()->getEnvironmentName(), $comparison->getSnapshot2()->getEnvironmentName()]);
    $I->assertSame('{"snapshot1":{"env":"prod"},"snapshot2":{"env":"staging"}}', $comparison->getMainData());
    $I->assertSame(1, $run->getChangedComparisons());

  }

  /** Everyone who sees the collection reads its runs: a source hidden from some of them is left out. */
  public function leavesOutTheSourcesHiddenInTheCollection(UnitTester $I): void
  {
    $owner = new User('owner@example.test');
    $group = new SourceGroup()->setName('Shop')->shareWith(new Organization('Acme', $owner));
    $group->setOwner($owner);
    foreach ($this->sources() as $source) {
      $group->addSource($source);
    }
    $group->getSources()->last()->restrictVisibility(Scope::PRIVATE);
    $schedule = new CaptureSchedule()->setName('Nightly')->setOwner($owner)->setSourceGroup($group)->setComparisonMode(CaptureSchedule::COMPARE_NONE);
    $captured = [];
    $capture = static function (Source $source) use (&$captured): Snapshot {
      $captured[] = $source->getLabel();

      return new Snapshot()->setSource($source)->setRawData('{}');
    };

    $this->handle($schedule, $capture);
    $I->assertSame(['Production'], $captured);

    // Private too, the collection is seen by the same person as the source.
    $captured = [];
    $group->shareWith(null);
    $this->handle($schedule, $capture);
    $I->assertSame(['Production', 'Staging'], $captured);
  }

  public function stopsWhenItsOwnerNoLongerSeesTheSource(UnitTester $I): void
  {
    $author = new User('author@example.test');
    $group = new SourceGroup()->setName('Shop')->shareWith(new Organization('Acme', $author));
    $group->setOwner($author);
    [$source] = $this->sources();
    $group->addSource($source->restrictVisibility(Scope::PRIVATE));
    $schedule = new CaptureSchedule()->setName('Nightly')->setOwner(new User('member@example.test'))->setTargetType(CaptureSchedule::TARGET_SOURCE)
      ->setSource($source)->setComparisonMode(CaptureSchedule::COMPARE_NONE);

    $run = $this->handle($schedule, static fn (): never => throw new \LogicException('Captured.'));
    $I->assertSame([CaptureSchedule::STATUS_FAILED, 'permission.error.schedule'], [$run->getStatus(), $run->getMessage()]);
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

  public function testsTheJourneyAsItsOwner(UnitTester $I): void
  {
    $owner = new User('owner@example.test');
    $persisted = [];
    // No browser answers there: the test ends in error, like a site that cannot be reached.
    [$run, $schedule] = $this->journeyRun(false, $persisted, $owner, 'ws://127.0.0.1:9/');

    $test = $run->getJourneyRun();
    $I->assertInstanceOf(WebJourneyRun::class, $test);
    $I->assertContains($test, $persisted);
    $I->assertSame($schedule, $test->getSchedule());
    $I->assertSame($owner, $test->getStartedBy());
    $I->assertSame('en', $test->getLocale());
    $I->assertSame(WebJourneyRun::STATUS_ERROR, $test->getStatus());
    $I->assertSame(CaptureSchedule::STATUS_FAILED, $run->getStatus());
    $I->assertSame(CaptureSchedule::STATUS_FAILED, $schedule->getLastStatus());
    $I->assertStringStartsWith('schedule.summary_journey', (string) $run->getMessage());
    $I->assertCount(2, explode("\n", (string) $run->getMessage()), 'The reason of the error follows the summary.');
  }

  public function skipsAJourneyAlreadyBeingTested(UnitTester $I): void
  {
    $persisted = [];
    [$run] = $this->journeyRun(true, $persisted);

    $I->assertSame(CaptureSchedule::STATUS_FAILED, $run->getStatus());
    $I->assertSame('schedule.journey_busy', $run->getMessage());
    $I->assertNull($run->getJourneyRun());
    $I->assertSame([], $persisted);
  }

  /**
   * @param list<object> $persisted
   *
   * @return array{CaptureScheduleRun, CaptureSchedule}
   */
  private function journeyRun(bool $busy, array &$persisted, ?User $owner = null, string $browser = 'ws://browser:3000/', bool $slotFree = true): array
  {
    $source = new Source()->setLabel('Shop')->setUrl('https://shop.test/')->setTypeCode(SourceType::WEB_PAGE->value);
    $journey = new WebJourney()->setName('Checkout')->setSource($source)->setScript('step("Ouvrir");');
    $schedule = new CaptureSchedule()
      ->setName('Nightly checkout')
      ->setTargetType(CaptureSchedule::TARGET_JOURNEY)
      ->setWebJourney($journey)
      ->setOwner($owner)
      ->setAiLocale('en')
      ->normalize();
    new \ReflectionProperty(CaptureSchedule::class, 'id')->setValue($schedule, 1);
    $run = new CaptureScheduleRun($schedule, true, new \DateTimeImmutable());
    $translator = new IdentityTranslator();
    $unused = static fn (string $class): object => new \ReflectionClass($class)->newInstanceWithoutConstructor();
    $entityManager = Stub::makeEmpty(EntityManagerInterface::class, [
      'find' => static fn (string $class): object => $class === CaptureSchedule::class ? $schedule : $run,
      'persist' => static function (object $entity) use (&$persisted): void {
        $persisted[] = $entity;
      },
      'isOpen' => true,
      'wrapInTransaction' => $slotFree,
    ]);
    $journeyRuns = Stub::make(WebJourneyRunRepository::class, ['hasActive' => $busy, 'prune' => null]);
    $tester = new JourneyTester(
      $entityManager,
      $journeyRuns,
      $unused(WebJourneyScreenshotRepository::class),
      new JourneyRunner(codecept_root_dir(), new NullLogger(), $browser),
      $unused(JourneyAgent::class),
      $unused(AiConnectorRepository::class),
      $unused(ConnectorVault::class),
      new MockClock(),
      new NullLogger(),
      $translator,
    );

    $handler = new RunCaptureScheduleHandler(
      $entityManager,
      $unused(SourceGroupCaptureBuilder::class),
      $unused(SourceGroupComparisonBuilder::class),
      Stub::make(SourceGroupSnapshotRepository::class),
      Stub::make(SnapshotRepository::class),
      new MockClock(),
      new NullLogger(),
      $translator,
      $unused(ScheduleChecker::class),
      $unused(ScheduledAnalysis::class),
      new ScheduleRunFinisher($entityManager, new MockClock(), $translator, $unused(ScheduleRunNotifier::class)),
      $tester,
      $journeyRuns,
      $unused(ScenarioExecutor::class),
      Stub::make(ScenarioRunRepository::class),
      new BrowserSlots($entityManager, $journeyRuns, Stub::make(ScenarioRunRepository::class), $this->bus(), new MockClock()),
      $this->bus(),
    );
    $handler(new RunCaptureSchedule(1, true, 1));

    return [$run, $schedule];
  }

  private function bus(): MessageBusInterface
  {
    return Stub::makeEmpty(MessageBusInterface::class, ['dispatch' => function (object $message, array $stamps = []): Envelope {
      return $this->sent[] = Envelope::wrap($message, $stamps);
    }]);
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

    return $this->handle($schedule, static fn (Source $source): ?Snapshot => isset($contents[$source->getLabel()])
      ? new Snapshot()->setSource($source)->setRawData($contents[$source->getLabel()])
      : null);
  }

  /** @param \Closure(Source, ?string, ?Environment): ?Snapshot $capture what SnapshotBuilder::buildSnapshot() returns */
  private function handle(CaptureSchedule $schedule, \Closure $capture): CaptureScheduleRun
  {
    new \ReflectionProperty(CaptureSchedule::class, 'id')->setValue($schedule, 1);
    $run = new CaptureScheduleRun($schedule, true, new \DateTimeImmutable());
    $translator = new IdentityTranslator();
    $snapshotBuilder = Stub::make(SnapshotBuilder::class, ['buildSnapshot' => $capture]);
    // Final services this schedule does not use: no rule, no analysis, no owner.
    $unused = static fn (string $class): object => new \ReflectionClass($class)->newInstanceWithoutConstructor();

    $entityManager = Stub::makeEmpty(EntityManagerInterface::class, [
      'find' => static fn (string $class): object => $class === CaptureSchedule::class ? $schedule : $run,
      'isOpen' => true,
    ]);
    $handler = new RunCaptureScheduleHandler(
      $entityManager,
      new SourceGroupCaptureBuilder($snapshotBuilder, $translator),
      new SourceGroupComparisonBuilder(new ComparisonBuilder(), Stub::make(SourceGroupSnapshotFormatter::class), new ComparisonFactory()),
      Stub::make(SourceGroupSnapshotRepository::class),
      Stub::make(SnapshotRepository::class),
      new MockClock(),
      new NullLogger(),
      $translator,
      $unused(ScheduleChecker::class),
      $unused(ScheduledAnalysis::class),
      new ScheduleRunFinisher($entityManager, new MockClock(), $translator, $unused(ScheduleRunNotifier::class)),
      $unused(JourneyTester::class),
      Stub::make(WebJourneyRunRepository::class),
      $unused(ScenarioExecutor::class),
      Stub::make(ScenarioRunRepository::class),
      $unused(BrowserSlots::class),
      $this->bus(),
      new Permissions($unused(OrganizationRoles::class)),
    );
    $handler(new RunCaptureSchedule(1, true, 1));

    return $run;
  }
}
