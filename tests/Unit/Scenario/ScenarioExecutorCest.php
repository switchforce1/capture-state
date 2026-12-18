<?php

declare(strict_types=1);

namespace Tests\Unit\Scenario;

use App\Builder\SnapshotBuilder;
use App\Entity\Scenario;
use App\Entity\ScenarioRun;
use App\Entity\ScenarioStep;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Journey\JourneyTester;
use App\Repository\ScenarioRunRepository;
use App\Repository\WebJourneyRunRepository;
use App\Scenario\ScenarioExecutor;
use Codeception\Stub;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\IdentityTranslator;
use Tests\Support\UnitTester;

final class ScenarioExecutorCest
{
  public function stopsAtTheFirstFailedStepByDefault(UnitTester $I): void
  {
    [$run, $captured] = $this->run(new Scenario(), ['Home' => 200, 'Cart' => 404, 'Account' => 200]);

    $I->assertSame(ScenarioRun::STATUS_FAILED, $run->getStatus());
    $I->assertSame(['Home', 'Cart'], $captured);
    $I->assertSame(
      [[1, 'Home', 'passed', 200], [2, 'Cart', 'failed', 404], [3, 'Account', 'skipped', null]],
      array_map(static fn (array $step): array => [$step['position'], $step['label'], $step['status'], $step['status_code']], $run->getSteps()),
    );
    $I->assertNull($run->getSteps()[2]['duration']);
    $I->assertSame(['passed' => 1, 'total' => 3], $run->getTally());
  }

  public function goesOnWhenAsked(UnitTester $I): void
  {
    [$run, $captured] = $this->run(new Scenario()->setOnFailure(Scenario::ON_FAILURE_CONTINUE), ['Home' => null, 'Cart' => 200]);

    $I->assertSame(ScenarioRun::STATUS_FAILED, $run->getStatus());
    $I->assertSame(['Home', 'Cart'], $captured);
    $I->assertSame(['failed', 'passed'], array_column($run->getSteps(), 'status'));
    $I->assertSame('scenario.error.capture_failed', $run->getSteps()[0]['message']);
  }

  public function passesWhenEveryStepPasses(UnitTester $I): void
  {
    [$run] = $this->run(new Scenario(), ['Home' => 200, 'Cart' => 302]);

    $I->assertSame(ScenarioRun::STATUS_PASSED, $run->getStatus());
    $I->assertNotNull($run->getFinishedAt());
  }

  public function reportsADeletedSourceOrJourney(UnitTester $I): void
  {
    $scenario = new Scenario()
      ->setOnFailure(Scenario::ON_FAILURE_CONTINUE)
      ->addStep(new ScenarioStep()->setKind(ScenarioStep::KIND_CAPTURE))
      ->addStep(new ScenarioStep());
    [$run] = $this->run($scenario, []);

    $I->assertSame(['error', 'error'], array_column($run->getSteps(), 'status'));
    $I->assertSame(['scenario.error.source_deleted', 'scenario.error.journey_deleted'], array_column($run->getSteps(), 'message'));
  }

  /**
   * @param array<string, ?int> $statuses the HTTP status of each source to capture, by label; null for no answer
   *
   * @return array{ScenarioRun, list<string>} the run, and the labels of the sources captured
   */
  private function run(Scenario $scenario, array $statuses): array
  {
    foreach (array_keys($statuses) as $label) {
      $scenario->addStep(new ScenarioStep()->setKind(ScenarioStep::KIND_CAPTURE)->setSource(new Source()->setLabel($label)->setUrl("https://shop.test/$label")));
    }
    $scenario->normalize();
    $run = new ScenarioRun($scenario, null, new \DateTimeImmutable());
    $captured = [];
    $snapshotBuilder = Stub::make(SnapshotBuilder::class, [
      'buildSnapshot' => static function (Source $source, ?string $cookies) use ($statuses, &$captured): ?Snapshot {
        $captured[] = $source->getLabel();
        $status = $statuses[$source->getLabel()];

        return $status === null ? null : new Snapshot()->setSource($source)->setRawData('<html></html>')->setStatusCode($status);
      },
    ]);
    $executor = new ScenarioExecutor(
      Stub::makeEmpty(EntityManagerInterface::class, ['isOpen' => true]),
      Stub::make(ScenarioRunRepository::class, ['prune' => null]),
      Stub::make(WebJourneyRunRepository::class, ['hasActive' => false]),
      new \ReflectionClass(JourneyTester::class)->newInstanceWithoutConstructor(),
      $snapshotBuilder,
      new MockClock(),
      new NullLogger(),
      new IdentityTranslator(),
    );
    $executor->execute($run);

    return [$run, $captured];
  }
}
