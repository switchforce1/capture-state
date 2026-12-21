<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * Response times: the timeline on a source's page and the availability on the
 * dashboard, both limited to what the user sees.
 */
final class ResponseTimelineCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'capture-state-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
  private User $outsider;
  private SourceGroup $group;
  private Source $source;
  private string $marker;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $this->marker = 'timeline-'.bin2hex(random_bytes(6));
    $this->user = new User("$this->marker@example.test");
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->outsider = new User("$this->marker-outsider@example.test");
    $this->outsider->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->group = (new SourceGroup())->setName("$this->marker-collection");
    $this->group->setOwner($this->user);
    $this->source = (new Source())->setLabel("$this->marker-source")->setUrl('https://example.test/items');
    $this->group->addSource($this->source);
    foreach ([$this->user, $this->outsider, $this->group, $this->source] as $entity) {
      $this->manager->persist($entity);
    }
    // Four answers in the last days: three successes, one server error, and a change of content.
    foreach ([[200, 120, 'a'], [200, 140, 'a'], [503, 900, 'b'], [200, 130, 'c']] as $i => [$status, $duration, $hash]) {
      $snapshot = (new Snapshot())->setSource($this->source)->setStatusCode($status)->setDurationMs($duration)->setSize(1000 + $i)
        ->setContentHash(str_repeat($hash, 64))->setRawData('{}');
      $snapshot->setCreatedAt(new \DateTimeImmutable(sprintf('-%d hours', 4 - $i)));
      $this->manager->persist($snapshot);
    }
    $this->manager->flush();
  }

  public function _after(): void
  {
    $this->connection->executeStatement('DELETE FROM snapshot WHERE source_id = ?', [$this->source->getId()]);
    $this->connection->delete('source', ['id' => $this->source->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$this->user->getId(), $this->outsider->getId()]);
    $this->kernel->shutdown();
  }

  public function theSourcePageShowsItsTimeline(FunctionalTester $I): void
  {
    $page = $this->login($this->user)->request('GET', self::BASE_URL.'/admin/source/'.$this->source->getId());

    $timeline = $page->filter('#source-timeline');
    Assert::assertCount(1, $timeline);
    $stats = $timeline->filter('.cs-timeline-stats')->text();
    Assert::assertStringContainsString('75', $stats, 'Three successes out of four.');
    Assert::assertStringContainsString('323 ms', $stats, 'The average response time.');
    Assert::assertStringContainsString('900 ms', $stats, 'The 95th percentile.');
    Assert::assertCount(4, $timeline->filter('circle.cs-timeline-point'));
    Assert::assertCount(1, $timeline->filter('circle.cs-timeline-point.is-error'));
    // From a to b, then from b to c.
    Assert::assertCount(2, $timeline->filter('line.cs-timeline-change'));
    Assert::assertCount(4, $timeline->filter('.cs-timeline-table tbody tr'));
    Assert::assertStringContainsString('503', $timeline->filter('.cs-timeline-table tbody tr')->eq(1)->text());
  }

  public function theDashboardShowsTheAvailabilityOfWhatTheUserSees(FunctionalTester $I): void
  {
    $section = $this->login($this->user)->request('GET', self::BASE_URL.'/admin')->filter('.cs-availability');
    Assert::assertCount(1, $section);
    $row = $section->filter('tr')->reduce(fn ($row): bool => str_contains($row->text(), "$this->marker-source"));
    Assert::assertCount(1, $row);
    Assert::assertStringContainsString('75', $row->filter('.badge')->text());
    Assert::assertStringContainsString('323 ms', $row->text());
    Assert::assertStringContainsString("$this->marker-collection", $section->text());

    $outsider = $this->login($this->outsider)->request('GET', self::BASE_URL.'/admin')->filter('.cs-availability');
    Assert::assertStringNotContainsString($this->marker, $outsider->text());
  }

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
