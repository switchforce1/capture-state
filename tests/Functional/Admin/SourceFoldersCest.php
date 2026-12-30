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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * Folders of a collection through nginx: created, nested, filled, deleted from the
 * collection's page, and out of reach of other users.
 */
final class SourceFoldersCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'cheqgaps-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
  private User $stranger;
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
    $this->marker = 'folders-'.bin2hex(random_bytes(6));
    $this->user = new User("$this->marker@example.test");
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->stranger = new User("$this->marker-stranger@example.test");
    $this->stranger->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->group = (new SourceGroup())->setName("$this->marker-collection");
    $this->group->setOwner($this->user);
    $this->source = (new Source())->setLabel("$this->marker-users")->setUrl('https://example.test/users');
    $this->group->addSource($this->source);
    foreach ([$this->user, $this->stranger, $this->group, $this->source] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
  }

  public function _after(): void
  {
    $this->connection->executeStatement('UPDATE source SET folder_id = NULL WHERE source_group_id = ?', [$this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM source_folder WHERE source_group_id = ?', [$this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM source WHERE source_group_id = ?', [$this->group->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$this->user->getId(), $this->stranger->getId()]);
    $this->kernel->shutdown();
  }

  public function foldersOrganizeTheSourcesOfACollection(FunctionalTester $I): void
  {
    $client = $this->login();
    $detail = self::BASE_URL.'/admin/source-group/'.$this->group->getUuid();
    $page = $client->request('GET', $detail);
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    $token = $page->filter('#cs-folder-form input[name="_token"]')->attr('value');
    $groupId = $this->group->getUuid();

    $client->request('POST', self::BASE_URL."/admin/source-group/$groupId/folders", ['_token' => $token, 'name' => 'API', 'parent' => '']);
    $api = $this->folderId('API');
    $client->request('POST', self::BASE_URL."/admin/source-group/$groupId/folders", ['_token' => $token, 'name' => 'v2', 'parent' => $api]);
    $v2 = $this->folderId('v2');
    $page = $client->request('POST', self::BASE_URL."/admin/source-group/$groupId/folders/$v2/update", ['_token' => $token, 'name' => 'v2', 'parent' => $v2]);
    Assert::assertStringContainsString('ne peut pas aller dans lui-même', $page->filter('.alert-danger')->text());

    $page = $client->request('POST', self::BASE_URL."/admin/source-group/$groupId/sources/{$this->source->getUuid()}/move", ['_token' => $token, 'folder' => $v2]);
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    Assert::assertSame($v2, $this->connection->fetchOne('SELECT f.uuid FROM source s JOIN source_folder f ON f.id = s.folder_id WHERE s.uuid = ?', [$this->source->getUuid()]));
    // The tree: the source under API / v2, the folder just changed marked.
    Assert::assertSame("$this->marker-users", $page->filter("#folder-$api #folder-$v2 #source-{$this->source->getUuid()} a")->first()->text());
    Assert::assertCount(1, $page->filter("#folder-$v2.is-current"));
    // The sidebar folds its sections, all but the current one, and lists no collection.
    Assert::assertCount(1, $page->filter('[data-cs-menu-group="menu.configuration"].is-current [data-cs-menu-toggle="menu.configuration"]'));
    Assert::assertCount(1, $page->filter('[data-cs-menu-toggle][aria-expanded="true"]'));
    Assert::assertCount(0, $page->filter('.cs-menu-group.is-current.is-folded'));
    Assert::assertCount(5, $page->filter('.cs-menu-group.is-folded [data-cs-menu-toggle][aria-expanded="false"]'));
    Assert::assertStringNotContainsString("$this->marker-collection", $page->filter('.ea-sidebar')->text());

    // The source's form offers this collection's folders, by path.
    $edit = $client->request('GET', self::BASE_URL.'/admin/source/'.$this->source->getUuid().'/edit');
    Assert::assertSame(['', 'API', 'API / v2'], $edit->filter('select[name="Source[folder]"] option')->each(static fn (Crawler $option): string => $option->attr('value') === '' ? '' : $option->text()));
    Assert::assertSame('API / v2', $edit->filter('select[name="Source[folder]"] option[selected]')->text());

    // Adding a source from a folder keeps to the collection: back link, saving, the source marked.
    $new = $client->request('GET', self::BASE_URL."/admin/source/new?folder=$v2");
    $back = $new->filter('.content-header-title .cs-back-link');
    Assert::assertStringContainsString("/admin/source-group/$groupId?folder=$v2#folder-$v2", $back->attr('href'));
    Assert::assertStringContainsString("$this->marker-collection / API / v2", $back->text());
    Assert::assertSame($v2, $new->filter('select[name="Source[folder]"] option[selected]')->attr('value'));
    $form = $new->filter('button[value="saveAndReturn"]')->form();
    $form['Source[label]'] = "$this->marker-orders";
    $form['Source[url]'] = 'https://example.test/orders';
    $page = $client->submit($form);
    $added = $this->connection->fetchOne('SELECT uuid FROM source WHERE label = ?', ["$this->marker-orders"]);
    Assert::assertSame($v2, $this->connection->fetchOne('SELECT f.uuid FROM source s JOIN source_folder f ON f.id = s.folder_id WHERE s.uuid = ?', [$added]));
    Assert::assertStringContainsString("/admin/source-group/$groupId?folder=$v2&source=$added", (string) $client->getHistory()->current()->getUri());
    Assert::assertCount(1, $page->filter("#folder-$v2 #source-$added.is-current"));
    Assert::assertStringContainsString("$this->marker-orders", $page->filter('.alert-success')->text());
    // Its page, opened from the tree, goes back to the collection too.
    $detail = $client->click($page->filter("#source-$added a")->first()->link());
    Assert::assertStringContainsString("/admin/source-group/$groupId?folder=$v2&source=$added#source-$added", $detail->filter('.content-header-title .cs-back-link')->attr('href'));
    $edit = $client->click($detail->selectLink('Modifier')->link());
    Assert::assertStringContainsString("/admin/source-group/$groupId?folder=$v2&source=$added#source-$added", $edit->filter('.content-header-title .cs-back-link')->attr('href'));
    $client->submit($edit->filter('button[value="saveAndReturn"]')->form());
    Assert::assertStringContainsString("/admin/source-group/$groupId?folder=$v2&source=$added", (string) $client->getHistory()->current()->getUri());

    // Another user reaches neither the folders nor the actions.
    $stranger = $this->login($this->stranger);
    $stranger->request('POST', self::BASE_URL."/admin/source-group/$groupId/folders/$api/delete", ['_token' => $token]);
    Assert::assertGreaterThanOrEqual(400, $stranger->getResponse()->getStatusCode());
    $stranger->request('GET', self::BASE_URL.'/admin/source-group/'.$groupId);
    Assert::assertSame(404, $stranger->getResponse()->getStatusCode());

    // Deleting API moves v2, and the source with it, up to the root.
    $client->request('POST', self::BASE_URL."/admin/source-group/$groupId/folders/$api/delete", ['_token' => $token]);
    Assert::assertFalse($this->connection->fetchOne('SELECT id FROM source_folder WHERE uuid = ?', [$api]));
    Assert::assertNull($this->connection->fetchOne('SELECT parent_id FROM source_folder WHERE uuid = ?', [$v2]));
    Assert::assertSame($v2, $this->connection->fetchOne('SELECT f.uuid FROM source s JOIN source_folder f ON f.id = s.folder_id WHERE s.uuid = ?', [$this->source->getUuid()]));
  }

  private function folderId(string $name): string
  {
    return $this->connection->fetchOne('SELECT uuid FROM source_folder WHERE source_group_id = ? AND name = ?', [$this->group->getId(), $name]);
  }

  private function login(?User $user = null): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => ($user ?? $this->user)->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
