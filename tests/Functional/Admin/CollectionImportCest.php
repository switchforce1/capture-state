<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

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
 * Importing an OpenAPI document through nginx: the collection, its folders, its
 * sources with their schema and its default environment belong to the user who
 * imported it, and to nobody else.
 */
final class CollectionImportCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'capture-state-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
  private User $stranger;
  private string $marker;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $this->marker = 'import-'.bin2hex(random_bytes(6));
    $this->user = new User("$this->marker@example.test");
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->stranger = new User("$this->marker-stranger@example.test");
    $this->stranger->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->manager->persist($this->user);
    $this->manager->persist($this->stranger);
    $this->manager->flush();
  }

  public function _after(): void
  {
    $groups = $this->connection->fetchFirstColumn('SELECT id FROM source_group WHERE owner_id = ?', [$this->user->getId()]);
    foreach ($groups as $group) {
      $this->connection->executeStatement('DELETE FROM source WHERE source_group_id = ?', [$group]);
      $this->connection->executeStatement('UPDATE source_folder SET parent_id = NULL WHERE source_group_id = ?', [$group]);
      $this->connection->executeStatement('DELETE FROM source_folder WHERE source_group_id = ?', [$group]);
      $this->connection->delete('source_group', ['id' => $group]);
    }
    $this->connection->executeStatement('DELETE FROM environment WHERE owner_id = ?', [$this->user->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$this->user->getId(), $this->stranger->getId()]);
    $this->kernel->shutdown();
  }

  public function importsAnOpenApiDocument(FunctionalTester $I): void
  {
    $client = $this->login($this->user);
    $page = $client->request('GET', self::BASE_URL.'/admin/source-group/import');
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    $token = $page->filter('.cs-import-form input[name="_token"]')->attr('value');

    $file = tempnam(sys_get_temp_dir(), 'openapi').'.yaml';
    file_put_contents($file, <<<'YAML'
      openapi: 3.1.0
      info: { title: Imported API }
      servers: [{ url: 'https://api.example.test' }]
      components:
        securitySchemes:
          bearer: { type: http, scheme: bearer }
      security: [{ bearer: [] }]
      paths:
        /users:
          get:
            tags: [users]
            summary: List users
            responses:
              '200':
                content:
                  application/json:
                    schema: { type: array, items: { type: object, required: [id] } }
          post:
            responses: { '201': { description: created } }
        /health:
          get:
            responses: { '200': { description: ok } }
      YAML);
    $client->request('POST', self::BASE_URL.'/admin/source-group/import', ['_token' => $token, 'name' => "$this->marker API"], ['file' => ['tmp_name' => $file, 'name' => 'openapi.yaml']]);
    unlink($file);
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    Assert::assertStringContainsString('2 sources importées depuis le fichier OpenAPI ; 1 requête écartée', $client->getResponse()->getContent());

    $this->manager->clear();
    $group = $this->manager->getRepository(SourceGroup::class)->findOneBy(['name' => "$this->marker API"]);
    Assert::assertNotNull($group);
    Assert::assertSame($this->user->getId(), $group->getOwner()?->getId());
    $environment = $group->getDefaultEnvironment();
    Assert::assertSame(['baseUrl' => 'https://api.example.test'], $environment?->getVariables());
    Assert::assertSame(['bearer'], $environment->getSecretNames());
    $sources = [];
    foreach ($group->getSources() as $source) {
      $sources[$source->getLabel()] = $source;
    }
    ksort($sources);
    Assert::assertSame(['GET /health', 'List users'], array_keys($sources));
    $users = $sources['List users'];
    Assert::assertInstanceOf(Source::class, $users);
    Assert::assertSame(['{{baseUrl}}/users', 'users'], [$users->getUrl(), $users->getFolderPath()]);
    Assert::assertSame('{"Authorization":"Bearer {{bearer}}"}', $users->getHeaders());
    Assert::assertStringContainsString('"required": [', (string) $users->getResponseSchema());
    Assert::assertNull($sources['GET /health']->getFolder());

    // Out of reach of other users.
    $other = $this->login($this->stranger);
    $other->request('GET', self::BASE_URL.'/admin/source-group/'.$group->getId());
    Assert::assertNotSame(200, $other->getResponse()->getStatusCode());
  }

  public function explainsWhatItCannotImport(FunctionalTester $I): void
  {
    $client = $this->login($this->user);
    $page = $client->request('GET', self::BASE_URL.'/admin/source-group/import');
    $token = $page->filter('.cs-import-form input[name="_token"]')->attr('value');

    $client->request('POST', self::BASE_URL.'/admin/source-group/import', ['_token' => $token, 'content' => '{"swagger": "2.0"}', 'unsafe' => '1']);
    Assert::assertSame(422, $client->getResponse()->getStatusCode());
    Assert::assertStringContainsString('Seuls les documents OpenAPI 3 sont pris en charge', $client->getResponse()->getContent());
    Assert::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM source_group WHERE owner_id = ?', [$this->user->getId()]));

    $client->request('POST', self::BASE_URL.'/admin/source-group/import', ['_token' => 'forged', 'content' => '{}']);
    Assert::assertSame(403, $client->getResponse()->getStatusCode());
  }

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
