<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Builder\ComparisonBuilder;
use App\Builder\SnapshotBuilder;
use App\Builder\SourceGroupCaptureBuilder;
use App\Builder\SourceGroupComparisonBuilder;
use App\Entity\Comparison;
use App\Entity\Environment;
use App\Entity\Organization;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Environment\EnvironmentComparison;
use App\Factory\ComparisonFactory;
use App\Factory\SnapshotFactory;
use App\Formatter\SourceGroupSnapshotFormatter;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\FunctionalTester;

/**
 * Environments: their secrets sealed and never shown again, shared like collections, and
 * "staging against prod", the collection captured in both then compared.
 */
final class EnvironmentsCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'cheqgaps-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
  private User $colleague;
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
    $this->marker = 'environments-'.bin2hex(random_bytes(6));
    $this->user = new User("$this->marker@example.test");
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->colleague = new User("$this->marker-colleague@example.test");
    $this->colleague->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->group = (new SourceGroup())->setName("$this->marker-collection");
    $this->group->setOwner($this->user);
    $this->source = (new Source())->setLabel("$this->marker-source")->setUrl('{{baseUrl}}/items')->setHeaders('{"Authorization": "Bearer {{token}}"}');
    $this->group->addSource($this->source);
    foreach ([$this->user, $this->colleague, $this->group, $this->source] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
  }

  public function _after(): void
  {
    $groupId = $this->group->getId();
    $users = [$this->user->getId(), $this->colleague->getId()];
    $this->connection->executeStatement('DELETE FROM comparison WHERE source_id = ?', [$this->source->getId()]);
    $this->connection->executeStatement('DELETE FROM source_group_comparison WHERE source_group_snapshot1_id IN (SELECT id FROM source_group_snapshot WHERE source_group_id = ?)', [$groupId]);
    $this->connection->executeStatement('DELETE FROM snapshot WHERE source_id = ?', [$this->source->getId()]);
    $this->connection->executeStatement('DELETE FROM source_group_snapshot WHERE source_group_id = ?', [$groupId]);
    $this->connection->delete('source', ['id' => $this->source->getId()]);
    $this->connection->delete('source_group', ['id' => $groupId]);
    $this->connection->executeStatement('DELETE FROM environment WHERE owner_id IN (?, ?)', $users);
    $this->connection->executeStatement('DELETE FROM organization WHERE owner_id IN (?, ?)', $users);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', $users);
    $this->kernel->shutdown();
  }

  public function secretsAreSealedAndNeverShownAgain(FunctionalTester $I): void
  {
    $client = $this->login();
    $page = $client->request('GET', self::BASE_URL.'/admin/environment/new');
    $token = $page->filter('input[name="Environment[_token]"]')->attr('value');

    // The form's script adds the rows; posted here as it would send them.
    $client->request('POST', self::BASE_URL.'/admin/environment/new', ['Environment' => [
      '_token' => $token,
      'name' => 'staging',
      'variableEntries' => [
        ['name' => 'baseUrl', 'value' => 'https://staging.example.test'],
        ['name' => 'token', 'value' => 'sealed-staging-token', 'secret' => '1'],
      ],
    ], 'ea' => ['newForm' => ['btn' => 'saveAndReturn']]]);
    Assert::assertLessThan(400, $client->getResponse()->getStatusCode(), $client->getResponse()->getContent());

    $row = $this->connection->fetchAssociative('SELECT uuid, variables, secrets, organization_id, team_id FROM environment WHERE owner_id = ?', [$this->user->getId()]);
    Assert::assertNotFalse($row);
    // Its creator's, shared with nobody.
    Assert::assertSame([null, null], [$row['organization_id'], $row['team_id']]);
    Assert::assertSame(['baseUrl' => 'https://staging.example.test'], json_decode($row['variables'], true));
    Assert::assertStringStartsWith('cs-sealed:v1:', $row['secrets']);
    Assert::assertStringNotContainsString('sealed-staging-token', $row['secrets']);

    // Neither the list, the detail nor the edit form shows the secret.
    foreach (['', '/'.$row['uuid'], '/'.$row['uuid'].'/edit'] as $path) {
      $client->request('GET', self::BASE_URL.'/admin/environment'.$path);
      Assert::assertSame(200, $client->getResponse()->getStatusCode());
      Assert::assertStringNotContainsString('sealed-staging-token', $client->getResponse()->getContent());
    }

    // Saved again with the secret left empty, it keeps its value.
    $edit = $client->request('GET', self::BASE_URL.'/admin/environment/'.$row['uuid'].'/edit');
    $client->submit($edit->selectButton('Sauvegarder les modifications')->form());
    Assert::assertLessThan(400, $client->getResponse()->getStatusCode());
    $this->manager->clear();
    Assert::assertSame(['token' => 'sealed-staging-token'], $this->manager->getRepository(Environment::class)->findOneBy(['uuid' => $row['uuid']])->getSecrets());
  }

  public function environmentsAreSharedLikeCollections(FunctionalTester $I): void
  {
    $environment = (new Environment())->setName('staging')->setOwner($this->user)->setVariables(['baseUrl' => 'https://staging.example.test']);
    $this->manager->persist($environment);
    $this->manager->flush();
    $colleague = $this->login($this->colleague);

    // Someone else's environment is neither listed nor opened.
    $page = $colleague->request('GET', self::BASE_URL.'/admin/environment');
    Assert::assertStringNotContainsString('staging.example.test', $page->html());
    Assert::assertSame(0, $page->filter('td:contains("staging")')->count());
    $colleague->request('GET', self::BASE_URL.'/admin/environment/'.$environment->getUuid().'/edit');
    Assert::assertSame(404, $colleague->getResponse()->getStatusCode());

    // Shared with an organization the colleague belongs to, it is listed and editable.
    $organization = new Organization("$this->marker-org", $this->user);
    $organization->addMember($this->colleague);
    $this->manager->persist($organization);
    $environment->setOrganization($organization);
    $this->manager->flush();
    $page = $colleague->request('GET', self::BASE_URL.'/admin/environment');
    Assert::assertSame(1, $page->filter('td:contains("staging")')->count());
    $edit = $colleague->request('GET', self::BASE_URL.'/admin/environment/'.$environment->getUuid().'/edit');
    Assert::assertSame(200, $colleague->getResponse()->getStatusCode());
    // Only its creator changes whom it is shared with.
    Assert::assertSame('disabled', $edit->filter('select[name="Environment[organization]"]')->attr('disabled'));
    $owner = $this->login();
    $edit = $owner->request('GET', self::BASE_URL.'/admin/environment/'.$environment->getUuid().'/edit');
    Assert::assertNull($edit->filter('select[name="Environment[organization]"]')->attr('disabled'));
    Assert::assertContains("$this->marker-org", $edit->filter('select[name="Environment[organization]"] option')->each(static fn ($option): string => $option->text()));

    // Back to its creator only, the colleague no longer reaches it.
    $this->connection->executeStatement('UPDATE environment SET organization_id = NULL WHERE id = ?', [$environment->getId()]);
    $colleague->request('GET', self::BASE_URL.'/admin/environment/'.$environment->getUuid());
    Assert::assertSame(404, $colleague->getResponse()->getStatusCode());
  }

  public function twoEnvironmentsAreComparedInOneGo(FunctionalTester $I): void
  {
    $staging = (new Environment())->setName('staging')->setOwner($this->user)->setVariables(['baseUrl' => 'https://staging.example.test'])->setSecrets(['token' => 'staging-token-1']);
    $prod = (new Environment())->setName('prod')->setOwner($this->user)->setVariables(['baseUrl' => 'https://prod.example.test'])->setSecrets(['token' => 'prod-token-123']);
    $this->group->setDefaultEnvironment($staging);
    $this->manager->persist($staging);
    $this->manager->persist($prod);
    $this->manager->flush();

    $sent = [];
    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
      $sent[$url] = $options['headers'];

      return new MockResponse(json_encode(['host' => parse_url($url, PHP_URL_HOST), 'version' => 3]), ['response_headers' => ['Content-Type: application/json']]);
    });
    $container = $this->kernel->getContainer();
    $snapshots = new SnapshotBuilder($client, new SnapshotFactory());
    $comparison = new EnvironmentComparison(
      new SourceGroupCaptureBuilder($snapshots, $container->get('translator')),
      new SourceGroupComparisonBuilder(
        new ComparisonBuilder(),
        new SourceGroupSnapshotFormatter($this->manager, $this->manager->getRepository(Snapshot::class)),
        new ComparisonFactory(),
      ),
      $this->manager,
      new MockClock('2026-12-20 10:00'),
    );

    $result = $comparison->compare($this->group, $staging, $prod, 'Release');
    Assert::assertSame(1, $result['compared']);
    Assert::assertSame(['https://staging.example.test/items', 'https://prod.example.test/items'], array_keys($sent));
    Assert::assertContains('Authorization: Bearer prod-token-123', $sent['https://prod.example.test/items']);

    $groupComparison = $result['comparison'];
    Assert::assertSame('Release : staging / prod', $groupComparison->getReason());
    Assert::assertSame('staging', $groupComparison->getSourceGroupSnapshot1()->getEnvironmentName());
    Assert::assertSame('prod', $groupComparison->getSourceGroupSnapshot2()->getEnvironmentName());
    $this->manager->clear();
    $saved = $this->manager->getRepository(Comparison::class)->findOneBy(['source' => $this->source->getId()]);
    Assert::assertTrue($saved->isChanged());
    Assert::assertSame('staging', $saved->getSnapshot1()->getEnvironmentName());
    Assert::assertSame('prod', $saved->getSnapshot2()->getEnvironmentName());

    // From the collection page: the action and its form, both environments offered.
    $browser = $this->login();
    $page = $browser->request('GET', self::BASE_URL.'/admin/source-group/'.$this->group->getUuid());
    Assert::assertCount(1, $page->filter('a[href*="/compare-environments"]'));
    $page = $browser->request('GET', self::BASE_URL.'/admin/source-group/'.$this->group->getUuid().'/compare-environments');
    // The collection's default one first, as reference.
    Assert::assertSame(['staging', 'prod'], $page->filter('select[name="first"] option')->each(static fn ($option): string => $option->text()));
    Assert::assertSame('staging', $page->filter('select[name="first"] option[selected]')->text());
    Assert::assertSame('prod', $page->filter('select[name="second"] option[selected]')->text());
    // The same environment twice is refused.
    $form = $page->filter('form[data-cs-compare-environments]')->form();
    $page = $browser->submit($form, ['first' => (string) $staging->getUuid(), 'second' => (string) $staging->getUuid()]);
    Assert::assertStringContainsString('Choisissez deux environnements différents', $page->filter('.alert-danger')->text());
  }

  public function captureScreenOffersTheEnvironments(FunctionalTester $I): void
  {
    $mine = (new Environment())->setName("$this->marker-mine")->setOwner($this->user)->setVariables(['baseUrl' => 'http://unreachable.invalid', 'token' => 't']);
    $theirs = (new Environment())->setName("$this->marker-theirs")->setOwner($this->colleague)->setVariables(['baseUrl' => 'http://other.invalid', 'token' => 't']);
    $this->manager->persist($mine);
    $this->manager->persist($theirs);
    $this->manager->flush();
    $count = fn (): int => (int) $this->connection->fetchOne('SELECT count(*) FROM snapshot WHERE source_id = ?', [$this->source->getId()]);

    $client = $this->login();
    $page = $client->request('GET', self::BASE_URL.'/admin/snapshot/capture?source='.$this->source->getUuid());
    Assert::assertCount(1, $page->filter(sprintf('select[name="environment"] option[value="%s"]', $mine->getUuid())));
    Assert::assertCount(0, $page->filter(sprintf('select[name="environment"] option[value="%s"]', $theirs->getUuid())));
    Assert::assertSame('', $page->filter('select[name="environment"] option')->first()->attr('value'));

    // Without a default environment on the collection, a source using a variable is refused.
    $page = $client->submitForm('Capturer', ['source' => (string) $this->source->getUuid(), 'environment' => '']);
    Assert::assertStringContainsString('aucun environnement ne s’applique', $page->filter('.alert-danger')->text());

    // With the chosen environment, the request is sent to its URL, which does not answer here.
    $page = $client->submitForm('Capturer', ['source' => (string) $this->source->getUuid(), 'environment' => (string) $mine->getUuid()]);
    Assert::assertStringNotContainsString('aucun environnement ne s’applique', $page->filter('.alert-danger')->text());
    Assert::assertSame((string) $mine->getUuid(), $page->filter('select[name="environment"] option[selected]')->attr('value'));

    // An environment not shared with the user is refused, even posted by hand.
    $client->request('POST', self::BASE_URL.'/admin/snapshot/capture', [
      '_token' => $page->filter('form.cs-capture-source input[name="_token"]')->attr('value'),
      'source' => (string) $this->source->getUuid(),
      'environment' => (string) $theirs->getUuid(),
    ]);
    Assert::assertStringContainsString('ne vous est pas partagé', $client->getCrawler()->filter('.alert-danger')->text());
    Assert::assertSame(0, $count());
  }

  private function login(?User $user = null): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => ($user ?? $this->user)->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
