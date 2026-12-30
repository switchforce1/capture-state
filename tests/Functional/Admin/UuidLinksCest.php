<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Identifier\Uuids;
use App\Kernel;
use App\Repository\ApiTokenRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/** Elements are designated by their UUID; their id is only a key of the database. */
final class UuidLinksCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'correct-horse-battery';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  /** @var array<string, User> */
  private array $users = [];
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
    $this->marker = 'uuid-'.bin2hex(random_bytes(6));
    foreach (['owner', 'stranger'] as $name) {
      $this->users[$name] = new User("$this->marker-$name@example.test");
      $this->users[$name]->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $this->manager->persist($this->users[$name]);
    }
    $this->group = (new SourceGroup())->setName("$this->marker-collection");
    $this->group->setOwner($this->users['owner']);
    $this->source = (new Source())->setLabel("$this->marker-source")->setUrl('https://example.test/items');
    $this->group->addSource($this->source);
    $this->manager->persist($this->group);
    $this->manager->persist($this->source);
    $this->manager->flush();
  }

  public function _after(): void
  {
    $this->connection->delete('source', ['source_group_id' => $this->group->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    foreach ($this->users as $user) {
      $this->connection->delete('api_token', ['user_id' => $user->getId()]);
      $this->connection->delete('app_user', ['id' => $user->getId()]);
    }
    $this->kernel->shutdown();
  }

  public function everyModelHasOne(FunctionalTester $I): void
  {
    $tables = [];
    foreach ($this->manager->getMetadataFactory()->getAllMetadata() as $metadata) {
      Assert::assertTrue($metadata->hasField('uuid'), $metadata->getName());
      $tables[] = $metadata->getTableName();
    }
    Assert::assertSame([], array_diff($tables, Uuids::TABLES));
    // Those written through DBAL too: any table with an id of its own.
    $identified = $this->connection->fetchFirstColumn(
      "SELECT table_name FROM information_schema.columns WHERE table_schema = 'public' AND column_name = 'id' AND table_name <> 'messenger_messages' ORDER BY table_name",
    );
    Assert::assertEqualsCanonicalizing(Uuids::TABLES, $identified);

    // Read back as it was given, and found under both.
    $this->manager->clear();
    $sources = $this->manager->getRepository(Source::class);
    $uuid = $this->source->getUuid();
    Assert::assertTrue(Uuids::isValid($uuid));
    Assert::assertSame('4', $uuid[14], 'Version 4.');
    Assert::assertSame($uuid, $sources->find($this->source->getId())->getUuid());
    Assert::assertSame($this->source->getId(), $sources->find($uuid)->getId());
    Assert::assertNull($sources->find('not-a-uuid'));
    $uuids = new Uuids($this->connection);
    Assert::assertSame($this->source->getId(), $uuids->id('source', $uuid));
    Assert::assertNull($uuids->id('source', "$uuid' OR 1=1"));
    Assert::assertSame($uuid, $uuids->uuid('source', $this->source->getId()));
  }

  public function pagesLinkWithItAndFormerLinksFollow(FunctionalTester $I): void
  {
    $client = $this->login('owner');
    $id = $this->source->getId();
    $uuid = $this->source->getUuid();
    $list = $client->request('GET', self::BASE_URL.'/admin/source?query='.$this->marker);
    $row = $list->filter('table.datagrid tbody tr[data-id]');
    Assert::assertSame($uuid, $row->attr('data-id'));
    Assert::assertSame($uuid, $row->filter('.form-batch-checkbox')->attr('value'), 'The batch actions.');
    Assert::assertGreaterThan(0, $row->filter("a[href*=\"/admin/source/$uuid\"]")->count());
    Assert::assertDoesNotMatchRegularExpression("~/admin/[a-z-]+/\d+[/\"?]~", $list->html());

    $page = $client->request('GET', self::BASE_URL."/admin/source/$uuid");
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    Assert::assertStringNotContainsString("source/$id\"", $page->html());

    // A bookmark from before keeps leading there, with its query.
    $client->followRedirects(false);
    foreach (["/admin/source/$id" => "/admin/source/$uuid", "/admin/source/$id/edit" => "/admin/source/$uuid/edit"] as $former => $current) {
      $client->request('GET', self::BASE_URL.$former);
      Assert::assertSame(301, $client->getInternalResponse()->getStatusCode(), $former);
      Assert::assertSame($current, parse_url((string) $client->getInternalResponse()->getHeader('Location'), PHP_URL_PATH));
    }
    $client->request('GET', self::BASE_URL."/admin/source/$id?back=collection");
    Assert::assertStringContainsString('back=collection', (string) $client->getInternalResponse()->getHeader('Location'));

    // Unknown, malformed, or someone else's: the same answer, which tells nothing.
    $stranger = $this->login('stranger');
    $stranger->followRedirects(false);
    foreach ([$uuid, $id, '00000000-0000-4000-8000-000000000000', 'not-a-uuid'] as $entity) {
      $stranger->request('GET', self::BASE_URL."/admin/source/$entity");
      Assert::assertSame(404, $stranger->getInternalResponse()->getStatusCode(), (string) $entity);
    }
  }

  public function theApiGivesItAndStillTakesTheFormerIds(FunctionalTester $I): void
  {
    $tokens = new ApiTokenRepository($this->connection);
    $token = $tokens->create((int) $this->users['owner']->getId(), 'ci', 30)['token'];
    $outside = $tokens->create((int) $this->users['stranger']->getId(), 'ci', 30)['token'];
    $get = static fn (string $path, string $token) => HttpClient::create()->request('GET', self::BASE_URL.'/api/v1'.$path, ['auth_bearer' => $token]);
    foreach ([$this->source->getUuid(), $this->source->getId()] as $id) {
      $source = $get("/sources/$id", $token)->toArray()['data'];
      Assert::assertSame([$this->source->getUuid(), $this->group->getUuid()], [$source['id'], $source['collection']['id']]);
      Assert::assertSame(404, $get("/sources/$id", $outside)->getStatusCode());
    }
    foreach ([$this->group->getUuid(), $this->group->getId()] as $collection) {
      Assert::assertSame([$this->source->getUuid()], array_column($get("/sources?collection_id=$collection", $token)->toArray()['data'], 'id'));
    }
    Assert::assertSame(404, $get('/sources/not-a-uuid', $token)->getStatusCode());
  }

  private function login(string $name): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $this->users[$name]->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
