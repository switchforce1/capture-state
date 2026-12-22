<?php

declare(strict_types=1);

namespace Tests\Functional\Builder;

use App\Entity\Scenario;
use App\Entity\ScenarioRun;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use App\Journey\BrowserSlots;
use App\Kernel;
use Codeception\Stub;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Tests\Support\FunctionalTester;

/**
 * The browser slots, on the database: a user's journey tests and scenario runs going on, however many
 * browser workers there are, without the tests of a scenario's steps nor runs that lost their worker.
 */
final class BrowserSlotsCest
{
  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
  private User $other;
  private SourceGroup $group;
  private Source $source;
  private WebJourney $journey;
  private Scenario $scenario;
  /** @var list<Envelope> */
  private array $sent = [];
  private BrowserSlots $slots;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'slots-'.bin2hex(random_bytes(6));
    $this->user = new User("$marker@example.test");
    $this->other = new User("$marker-other@example.test");
    $this->group = (new SourceGroup())->setName("$marker-collection");
    $this->group->setOwner($this->user);
    $this->source = (new Source())->setLabel("$marker-web")->setUrl('https://example.test/shop')->setTypeCode('WEB_PAGE');
    $this->group->addSource($this->source);
    $this->journey = (new WebJourney())->setName("$marker-journey")->setSource($this->source)->setScript('page.goto("/")')->setOwner($this->user);
    $this->scenario = (new Scenario())->setName("$marker-scenario")->setSourceGroup($this->group);
    foreach ([$this->user, $this->other, $this->group, $this->source, $this->journey, $this->scenario] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
    $this->sent = [];
    $bus = Stub::makeEmpty(MessageBusInterface::class, ['dispatch' => function (object $message, array $stamps = []): Envelope {
      return $this->sent[] = Envelope::wrap($message, $stamps);
    }]);
    $this->slots = new BrowserSlots($this->manager, $this->manager->getRepository(WebJourneyRun::class), $this->manager->getRepository(ScenarioRun::class), $bus, new MockClock());
  }

  public function _after(): void
  {
    $this->connection->delete('scenario', ['id' => $this->scenario->getId()]);
    $this->connection->delete('web_journey', ['id' => $this->journey->getId()]);
    $this->connection->delete('source', ['id' => $this->source->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$this->user->getId(), $this->other->getId()]);
    $this->kernel->shutdown();
  }

  public function aUserRunsAtMostTwoTestsAtOnce(FunctionalTester $I): void
  {
    $this->journeyRun($this->user, 'now');
    $second = $this->journeyRun($this->user, null);
    Assert::assertTrue($this->slots->claim($this->user, fn () => $second->start(new \DateTimeImmutable())));
    Assert::assertSame(WebJourneyRun::STATUS_RUNNING, $this->status('web_journey_run', $second->getId()), 'The start is committed with the claim.');

    $third = $this->journeyRun($this->user, null);
    $called = false;
    Assert::assertFalse($this->slots->claim($this->user, function () use (&$called): void {
      $called = true;
    }));
    Assert::assertFalse($called);
    Assert::assertSame(WebJourneyRun::STATUS_QUEUED, $third->getStatus());

    // Each user has their own slots, and a run nobody started is not limited.
    Assert::assertTrue($this->slots->claim($this->other, static fn () => null));
    Assert::assertTrue($this->slots->claim(null, static fn () => null));

    $this->slots->postpone($third);
    Assert::assertSame($third, $this->sent[0]->getMessage());
    Assert::assertSame(BrowserSlots::RETRY_DELAY_MS, $this->sent[0]->last(DelayStamp::class)?->getDelay());
  }

  public function aScenarioTakesOneSlotWithItsStepsAndStaleRunsAreFreed(FunctionalTester $I): void
  {
    $scenarioRun = new ScenarioRun($this->scenario, $this->user, new \DateTimeImmutable());
    $scenarioRun->start(new \DateTimeImmutable());
    $this->manager->persist($scenarioRun);
    // The test of the scenario's step runs within the scenario's slot.
    $this->journeyRun($this->user, 'now')->setScenarioRun($scenarioRun);
    // Its worker stopped twenty minutes ago.
    $this->journeyRun($this->user, '-20 minutes');
    $this->manager->flush();

    Assert::assertTrue($this->slots->claim($this->user, fn () => $this->journeyRun($this->user, null)->start(new \DateTimeImmutable())));
    Assert::assertFalse($this->slots->claim($this->user, static fn () => null));
  }

  private function journeyRun(User $user, ?string $startedAt): WebJourneyRun
  {
    $run = new WebJourneyRun($this->journey, $user, new \DateTimeImmutable());
    if ($startedAt !== null) {
      $run->start(new \DateTimeImmutable($startedAt));
    }
    $this->manager->persist($run);
    $this->manager->flush();

    return $run;
  }

  private function status(string $table, ?int $id): string
  {
    return (string) $this->connection->fetchOne("SELECT status FROM $table WHERE id = ?", [$id]);
  }
}
