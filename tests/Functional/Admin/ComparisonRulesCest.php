<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Builder\ComparisonBuilder;
use App\Entity\Comparison;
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
 * Comparison rules from the admin: written in the source form, and "Ignore this
 * field" on a comparison, which adds the rule and computes the comparison again.
 */
final class ComparisonRulesCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'capture-state-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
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
    $this->marker = 'rules-'.bin2hex(random_bytes(6));
    $this->user = new User("$this->marker@example.test");
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->group = (new SourceGroup())->setName("$this->marker-collection");
    $this->group->setOwner($this->user);
    $this->source = (new Source())->setLabel("$this->marker-source")->setUrl('https://api.example.test/items');
    $this->group->addSource($this->source);
    foreach ([$this->user, $this->group, $this->source] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
  }

  public function _after(): void
  {
    $this->connection->executeStatement('DELETE FROM comparison WHERE source_id = ?', [$this->source->getId()]);
    $this->connection->executeStatement('DELETE FROM snapshot WHERE source_id = ?', [$this->source->getId()]);
    $this->connection->delete('source', ['id' => $this->source->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->delete('app_user', ['id' => $this->user->getId()]);
    $this->kernel->shutdown();
  }

  public function aChangedFieldIsIgnoredFromTheComparisonPage(FunctionalTester $I): void
  {
    $comparison = $this->comparison(
      ['generatedAt' => '2026-12-20T08:00:00Z', 'items' => [['id' => 1, 'price' => 10]]],
      ['generatedAt' => '2026-12-20T09:00:00Z', 'items' => [['id' => 1, 'price' => 12]]],
    );
    $client = $this->login();

    $page = $client->request('GET', self::BASE_URL.'/admin/comparison/'.$comparison->getId());
    Assert::assertSame(['generatedAt', 'items[0].price'], $page->filter('.cs-changed-path-list code')->each(static fn ($code): string => $code->text()));
    Assert::assertSame('items[*].price', $page->filter('[data-cs-ignore-exact="items[0].price"]')->attr('data-cs-ignore-path'));

    // The modal's form, as its script fills it for the first path, on the collection.
    $form = $page->filter('#cs-ignore-path form')->form(['path' => 'generatedAt', 'scope' => 'collection']);
    $page = $client->submit($form);
    Assert::assertStringContainsString('Le chemin generatedAt est désormais ignoré pour la collection', $page->filter('.alert-success')->text());
    Assert::assertSame(['items[0].price'], $page->filter('.cs-changed-path-list code')->each(static fn ($code): string => $code->text()));
    Assert::assertStringContainsString('1 différence écartée', $page->filter('[data-cs-ignored]')->text());

    $page = $client->submit($page->filter('#cs-ignore-path form')->form(['path' => 'items[*].price', 'scope' => 'source']));
    Assert::assertStringContainsString('Aucune différence significative', $page->filter('.cs-changed-paths')->text());

    $this->manager->clear();
    $saved = $this->manager->find(Comparison::class, $comparison->getId());
    Assert::assertFalse($saved->isChanged());
    Assert::assertSame(2, $saved->getIgnoredDifferences());
    Assert::assertSame("ignore generatedAt", $this->manager->find(SourceGroup::class, $this->group->getId())->getComparisonRulesText());
    Assert::assertSame("ignore items[*].price", $this->manager->find(Source::class, $this->source->getId())->getComparisonRulesText());

    // With nothing left to ignore the page has no modal: the first form again, with a path that cannot be written.
    $page = $client->submit($form, ['path' => 'items..price', 'scope' => 'source']);
    Assert::assertStringContainsString('Ce chemin ne peut pas être ignoré', $page->filter('.alert-danger')->text());
  }

  public function rulesAreWrittenInTheSourceForm(FunctionalTester $I): void
  {
    $client = $this->login();
    $edit = $client->request('GET', self::BASE_URL.'/admin/source/'.$this->source->getId().'/edit');
    $form = $edit->selectButton('Sauvegarder les modifications')->form();

    $page = $client->submit($form, ['Source[comparisonRulesText]' => "ignore meta.generatedAt\nfrobnicate items"]);
    Assert::assertSame(422, $client->getResponse()->getStatusCode());
    Assert::assertStringContainsString('Ligne 2 : la règle doit commencer par ignore', $page->filter('.invalid-feedback, .form-error-message')->text(''));
    // What was typed is shown again.
    Assert::assertStringContainsString('frobnicate items', $page->filter('textarea[name="Source[comparisonRulesText]"]')->text());

    $form = $page->selectButton('Sauvegarder les modifications')->form();
    $client->submit($form, ['Source[comparisonRulesText]' => "ignore meta.generatedAt\r\nnumber items[*].price 2%"]);
    Assert::assertLessThan(400, $client->getResponse()->getStatusCode());
    $this->manager->clear();
    Assert::assertSame(
      [['path' => 'meta.generatedAt', 'kind' => 'ignore'], ['path' => 'items[*].price', 'kind' => 'number', 'percent' => 2.0]],
      $this->connection->fetchOne('SELECT comparison_rules FROM source WHERE id = ?', [$this->source->getId()]) |> (static fn (string $json): array => json_decode($json, true)),
    );
  }

  private function login(): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $this->user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }

  /**
   * @param array<string, mixed> $first
   * @param array<string, mixed> $second
   */
  private function comparison(array $first, array $second): Comparison
  {
    $snapshots = [];
    foreach ([$first, $second] as $data) {
      $snapshot = (new Snapshot())->setSource($this->source)->setRawData(json_encode($data))->setData($data);
      $this->manager->persist($snapshot);
      $snapshots[] = $snapshot;
    }
    $comparison = (new Comparison())->setReason($this->marker)->setSource($this->source)->setSnapshot1($snapshots[0])->setSnapshot2($snapshots[1]);
    (new ComparisonBuilder())->refreshComparisonData($comparison);
    $this->manager->persist($comparison);
    $this->manager->flush();

    return $comparison;
  }
}
