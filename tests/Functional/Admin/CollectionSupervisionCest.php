<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\CaptureSchedule;
use App\Entity\Environment;
use App\Entity\Organization;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\User;
use App\Factory\ComparisonFactory;
use App\Factory\SnapshotFactory;
use App\Kernel;
use App\Organization\OrganizationRoles;
use App\Permission\Permissions;
use App\Permission\Scope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/** An application administrator sees every collection, private ones included, changes none of others' and deletes any. */
final class CollectionSupervisionCest
{
  private const string BASE_URL = 'http://nginx';
  private const string PASSWORD = 'cheqgaps-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private string $marker;
  /** @var array<string, User> */
  private array $users = [];
  /** @var array<string, SourceGroup> */
  private array $groups = [];
  /** @var array<string, Source> */
  private array $sources = [];
  /** @var array<string, Snapshot> */
  private array $snapshots = [];
  private Organization $organization;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $this->marker = 'collections-'.bin2hex(random_bytes(6));
    foreach (['owner', 'stranger', 'administrator'] as $name) {
      $this->users[$name] = new User("$this->marker-$name@example.test");
      $this->users[$name]->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $this->manager->persist($this->users[$name]);
    }
    $this->users['administrator']->setAdministrator(true);
    $this->manager->persist($this->organization = new Organization("$this->marker-org", $this->users['owner']));
    $environment = (new Environment())->setName('personal')->setOwner($this->users['owner']);
    $this->manager->persist($environment);
    foreach (['private', 'shared', 'other'] as $name) {
      $this->groups[$name] = (new SourceGroup())->setName("$this->marker-$name");
      $this->groups[$name]->setOwner($this->users['owner']);
      $this->sources[$name] = (new Source())->setLabel("$this->marker-$name-source")->setUrl('https://example.test/items');
      $this->groups[$name]->addSource($this->sources[$name]);
      $this->manager->persist($this->groups[$name]);
      $this->manager->persist($this->sources[$name]);
      $captures = (new SourceGroupSnapshot())->setName("$this->marker-$name-captures")->setSourceGroup($this->groups[$name]);
      $this->manager->persist($captures);
      foreach (['1', '2'] as $n) {
        $this->snapshots[$name.$n] = (new SnapshotFactory())->create($this->sources[$name])->setSourceGroupSnapshot($captures);
        $this->snapshots[$name.$n]->setData([])->setRawData('{}');
        $this->manager->persist($this->snapshots[$name.$n]);
      }
      $comparison = (new SourceGroupComparison())->setReason("$this->marker-$name")->setSourceGroupSnapshot1($captures)->setSourceGroupSnapshot2($captures);
      $this->manager->persist($comparison);
      $schedule = (new CaptureSchedule())->setOwner($this->users['owner'])->setName("$this->marker-$name-schedule")->setEnabled(false)
        ->setTargetType(CaptureSchedule::TARGET_SOURCE)->setSource($this->sources[$name]);
      $this->manager->persist($schedule);
    }
    $this->groups['shared']->shareWith($this->organization);
    $this->sources['shared']->setOwner($this->users['owner'])->restrictVisibility(Scope::PRIVATE);
    // The second capture shares the content of the first; one comparison crosses two collections.
    $this->snapshots['private2']->sharePayloadOf($this->snapshots['private1']);
    foreach ([['private1', 'private2'], ['other1', 'private1'], ['other1', 'other2']] as [$first, $second]) {
      $this->manager->persist((new ComparisonFactory())->create($this->snapshots[$first], $this->snapshots[$second])
        ->setSource($this->snapshots[$first]->getSource())->setReason("$this->marker-$first-$second"));
    }
    $this->manager->flush();
  }

  public function _after(): void
  {
    $users = [array_map(static fn (User $user): int => (int) $user->getId(), array_values($this->users))];
    $in = [ArrayParameterType::INTEGER];
    $sources = 'SELECT s.id FROM source s JOIN source_group g ON g.id = s.source_group_id WHERE g.owner_id IN (?)';
    $captures = 'SELECT c.id FROM source_group_snapshot c JOIN source_group g ON g.id = c.source_group_id WHERE g.owner_id IN (?)';
    foreach ([
      'DELETE FROM audit_log WHERE actor_id IN (?)', 'DELETE FROM capture_schedule WHERE owner_id IN (?)',
      "DELETE FROM comparison WHERE source_id IN ($sources)", "DELETE FROM source_group_comparison WHERE source_group_snapshot1_id IN ($captures)",
      "DELETE FROM snapshot WHERE source_id IN ($sources)", "DELETE FROM source_group_snapshot WHERE id IN ($captures)",
      "DELETE FROM source WHERE id IN ($sources)", 'DELETE FROM source_group WHERE owner_id IN (?)',
      'DELETE FROM environment WHERE owner_id IN (?)', 'DELETE FROM organization WHERE owner_id IN (?)', 'DELETE FROM app_user WHERE id IN (?)',
    ] as $sql) {
      $this->connection->executeStatement($sql, $users, $in);
    }
    $this->kernel->shutdown();
  }

  public function theyReadEveryCollectionAndChangeNone(FunctionalTester $I): void
  {
    $client = $this->login('administrator');
    foreach (['private', 'shared'] as $name) {
      $id = $this->groups[$name]->getUuid();
      $page = $this->get($client, "/admin/source-group/$id");
      Assert::assertStringContainsString("$this->marker-$name-source", $page->text(), 'Private, and even a source kept to its owner.');
      Assert::assertCount(0, $page->filter('a[href*="/source-group/'.$id.'/edit"]'));
      $this->get($client, '/admin/source/'.$this->sources[$name]->getUuid());
      $this->get($client, '/admin/snapshot/'.$this->snapshots[$name.'1']->getUuid());

      // A real form, saved: refused, whatever the page offers.
      $form = $client->request('GET', self::BASE_URL."/admin/source-group/$id/edit")->filter('form[name="SourceGroup"]');
      if ($form->count() > 0) {
        $client->submit($form->form(), ['SourceGroup[name]' => "$this->marker-changed"]);
      }
      Assert::assertSame("$this->marker-$name", $this->connection->fetchOne('SELECT name FROM source_group WHERE uuid = ?', [$id]));
    }

    $administrator = $this->users['administrator'];
    $roles = new OrganizationRoles($this->connection);
    $permissions = new Permissions($roles);
    Assert::assertSame(OrganizationRoles::VIEWER, $roles->forCollection($administrator, $this->groups['private']));
    Assert::assertNull($roles->forCollection($this->users['stranger'], $this->groups['private']));
    // An editor of the organization: its collection, not the source kept to its owner.
    $this->organization->addMember($administrator);
    $this->manager->flush();
    $roles->reset();
    Assert::assertTrue($permissions->allowsEditing($administrator, $this->groups['shared']));
    Assert::assertTrue($permissions->allowsSeeing($administrator, $this->sources['shared']));
    Assert::assertFalse($permissions->allowsEditing($administrator, $this->sources['shared']));
    Assert::assertFalse($permissions->canManage($administrator, $this->sources['shared']));
  }

  public function theyRunEveryActionButNoChange(FunctionalTester $I): void
  {
    $client = $this->login('administrator');
    $source = $this->sources['private']->getUuid();
    $page = $this->get($client, "/admin/source/$source");
    $token = $page->filter('form[action*="/test-endpoint"] input[name="_token"]')->first()->attr('value');
    $post = function (string $path) use ($client, $token): string {
      return $client->request('POST', self::BASE_URL.$path, ['_token' => $token])->text();
    };
    // Sent: only the host, which does not exist, fails.
    foreach (["/admin/source/$source/test-endpoint", "/admin/source/$source/create-snapshot"] as $path) {
      Assert::assertStringNotContainsString('mais pas le modifier', $post($path), $path);
      Assert::assertStringNotContainsString('lecture seule', $client->getCrawler()->text(), $path);
      Assert::assertSame(200, $client->getResponse()->getStatusCode(), $path);
    }
    // Run now, on a schedule of someone else.
    [$scheduleId, $schedule] = $this->connection->fetchNumeric('SELECT id, uuid FROM capture_schedule WHERE source_id = ?', [$this->sources['private']->getId()]);
    Assert::assertGreaterThan(0, $this->get($client, "/admin/capture-schedule/$schedule")->filter('[action*="/run-now"], [formaction*="/run-now"]')->count());
    $post("/admin/capture-schedule/$schedule/run-now");
    Assert::assertSame(1, $this->count('capture_schedule_run', 'schedule_id', $scheduleId));
    // A new calculation of a comparison.
    $comparison = $this->connection->fetchOne('SELECT uuid FROM comparison WHERE source_id = ?', [$this->sources['private']->getId()]);
    $this->connection->update('comparison', ['ignored_differences' => 7], ['uuid' => $comparison]);
    $post("/admin/comparison/$comparison/refresh-data");
    Assert::assertSame(0, (int) $this->connection->fetchOne('SELECT ignored_differences FROM comparison WHERE uuid = ?', [$comparison]));
    // A copy is a new source; the source itself stays as it is.
    $post("/admin/source/$source/duplicate");
    Assert::assertSame(2, $this->count('source', 'source_group_id', (int) $this->groups['private']->getId()));
    $edit = $client->request('GET', self::BASE_URL."/admin/source/$source/edit")->filter('form[name="Source"]')->form();
    $page = $client->submit($edit, ['Source[label]' => "$this->marker-changed"]);
    Assert::assertStringContainsString('mais pas le modifier', $page->text());
    Assert::assertSame("$this->marker-private-source", $this->connection->fetchOne('SELECT label FROM source WHERE uuid = ?', [$source]));
    // A capture goes, alone.
    $capture = $this->snapshots['shared2']->getUuid();
    $token = $this->get($client, "/admin/snapshot/$capture")->filter('input[name="token"]')->first()->attr('value');
    $client->request('POST', self::BASE_URL."/admin/snapshot/$capture/delete", ['token' => $token]);
    Assert::assertSame(0, $this->count('snapshot', 'uuid', $capture));
  }

  public function theyDeleteAnyCollectionWithAllItHolds(FunctionalTester $I): void
  {
    $id = (int) $this->groups['private']->getId();
    $uuid = $this->groups['private']->getUuid();
    // Nobody else reaches it.
    $stranger = $this->login('stranger');
    $stranger->request('GET', self::BASE_URL."/admin/source-group/$uuid");
    Assert::assertGreaterThanOrEqual(400, $stranger->getResponse()->getStatusCode());

    $client = $this->login('administrator');
    $page = $this->get($client, "/admin/source-group/$uuid");
    Assert::assertStringContainsString('Supprimer définitivement la collection « '."$this->marker-private", html_entity_decode($page->html(), ENT_QUOTES | ENT_HTML5));
    $token = $page->filter('input[name="token"]')->first()->attr('value');
    // The address the button posts to.
    $delete = (string) $page->filter('[data-action-confirmation-message]')->first()->attr('formaction');
    Assert::assertStringEndsWith("/admin/source-group/$uuid/delete", (string) parse_url($delete, PHP_URL_PATH));
    $client->request('POST', self::BASE_URL."/admin/source-group/$uuid/delete", ['token' => 'wrong']);
    Assert::assertSame(1, $this->count('source_group', 'id', $id));
    $client->request('POST', self::BASE_URL."/admin/source-group/$uuid/delete", ['token' => $token]);
    Assert::assertSame(200, $client->getResponse()->getStatusCode());

    Assert::assertSame(0, $this->count('source_group', 'id', $id));
    foreach (['source' => 'source_group_id', 'source_group_snapshot' => 'source_group_id'] as $table => $column) {
      Assert::assertSame(0, $this->count($table, $column, $id), $table);
    }
    $source = (int) $this->sources['private']->getId();
    foreach (['snapshot', 'comparison', 'capture_schedule'] as $table) {
      Assert::assertSame(0, $this->count($table, 'source_id', $source), $table);
    }
    // The other collection keeps everything but the comparison with a deleted capture.
    $other = (int) $this->sources['other']->getId();
    Assert::assertSame([2, 1, 1], [$this->count('snapshot', 'source_id', $other), $this->count('comparison', 'source_id', $other), $this->count('capture_schedule', 'source_id', $other)]);
    Assert::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'collection.deleted' AND subject_id = ? AND actor_id = ?", [$id, $this->users['administrator']->getId()]));
  }

  private function count(string $table, string $column, int|string $id): int
  {
    return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM $table WHERE $column = ?", [$id]);
  }

  private function get(HttpBrowser $client, string $path): Crawler
  {
    $page = $client->request('GET', self::BASE_URL.$path);
    Assert::assertSame(200, $client->getResponse()->getStatusCode(), $path);

    return $page;
  }

  private function login(string $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $this->users[$user]->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
