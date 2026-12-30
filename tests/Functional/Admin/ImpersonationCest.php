<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\SourceGroup;
use App\Entity\User;
use App\Kernel;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/** Application administrators, made by a command, sign in as another user and come back. */
final class ImpersonationCest
{
  private const string BASE_URL = 'http://nginx';
  private const string PASSWORD = 'cheqgaps-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private string $marker;
  /** @var array<string, User> */
  private array $users = [];
  private SourceGroup $group;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $this->marker = 'impersonation-'.bin2hex(random_bytes(6));
    foreach (['admin', 'other-admin', 'user'] as $name) {
      $this->users[$name] = new User("$this->marker-$name@example.test");
      $this->users[$name]->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $this->manager->persist($this->users[$name]);
    }
    $this->group = (new SourceGroup())->setName("$this->marker-collection");
    $this->group->setOwner($this->users['user']);
    $this->manager->persist($this->group);
    $this->manager->flush();
    $this->administrator('admin');
    $this->administrator('other-admin');
  }

  public function _after(): void
  {
    $ids = array_values(array_map(static fn (User $user): int => (int) $user->getId(), $this->users));
    $this->connection->executeStatement("DELETE FROM audit_log WHERE actor_id IN (:ids) OR impersonator_id IN (:ids) OR (subject_type = 'user' AND subject_id IN (:ids))", ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM api_token WHERE user_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
    $this->kernel->shutdown();
  }

  public function anAdministratorActsAsAUserAndComesBack(FunctionalTester $I): void
  {
    $browser = $this->login('admin');
    $page = $this->accounts($browser);
    Assert::assertCount(3, $page->filter('[data-cs-grid] tbody tr'));
    Assert::assertSame($this->users['admin']->getUserIdentifier(), $page->filter('[data-cs-grid] tbody tr')->first()->filter('td[data-column="email"]')->text());
    Assert::assertCount(1, $page->filter('form[action="/admin/impersonation"]'), 'Neither themselves nor another administrator.');
    // An administrator reads the collection, and only changes it as its user.
    $page = $browser->request('GET', self::BASE_URL.'/admin/source-group/'.$this->group->getUuid());
    Assert::assertStringContainsString($this->group->getName(), $page->text());
    Assert::assertCount(0, $page->filter('a[href*="/source-group/'.$this->group->getUuid().'/edit"]'));

    $page = $browser->submit($this->accounts($browser)->filter('form[action="/admin/impersonation"]')->form());
    Assert::assertSame(self::BASE_URL.'/admin', $browser->getRequest()->getUri());
    Assert::assertStringContainsString($this->users['user']->getUserIdentifier(), $page->filter('[data-cs-impersonation]')->text());
    // The user's rights, no more: their collection, not the accounts.
    Assert::assertStringContainsString($this->group->getName(), $browser->request('GET', self::BASE_URL.'/admin/source-group')->text());
    $browser->request('GET', self::BASE_URL.'/admin/user');
    Assert::assertSame(403, $browser->getResponse()->getStatusCode());

    // Their means of access stay theirs.
    $form = $browser->request('GET', self::BASE_URL.'/admin/api-tokens')->filter('form[action$="/api-tokens/create"]')->form();
    Assert::assertStringContainsString('par son titulaire', $browser->submit($form, ['name' => 'x'])->text());
    Assert::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM api_token WHERE user_id = ?', [$this->users['user']->getId()]));
    $form = $browser->request('GET', self::BASE_URL.'/admin/security/two-factor')->filter('form[action$="/two-factor/start"]')->form();
    Assert::assertCount(0, $browser->submit($form)->filter('[data-cs-totp-secret]'));

    // A change is the user's, with the administrator's name.
    $form = $browser->request('GET', self::BASE_URL.'/admin/source-group/'.$this->group->getUuid().'/edit')->filter('form[name="SourceGroup"]')->form();
    $browser->submit($form, ['SourceGroup[name]' => "$this->marker-renamed"]);
    Assert::assertSame(
      ['collection.updated', $this->users['user']->getUserIdentifier(), $this->users['admin']->getUserIdentifier()],
      $this->connection->fetchNumeric('SELECT action, actor_email, impersonator_email FROM audit_log WHERE actor_id = ? ORDER BY id DESC LIMIT 1', [$this->users['user']->getId()]),
    );

    $page = $browser->submit($browser->request('GET', self::BASE_URL.'/admin')->filter('[data-cs-impersonation] form')->form());
    Assert::assertSame(self::BASE_URL.'/admin/user', $browser->getRequest()->getUri());
    Assert::assertCount(0, $page->filter('[data-cs-impersonation]'));

    // Both read it in their log.
    foreach (['admin' => $browser, 'user' => $this->login('user')] as $name => $reader) {
      $audit = $reader->request('GET', self::BASE_URL.'/admin/settings/audit');
      $actions = $audit->filter('[data-cs-audit-action]')->each(static fn (Crawler $row): string => $row->attr('data-cs-audit-action'));
      foreach (['impersonation.started', 'impersonation.ended', 'collection.updated'] as $action) {
        Assert::assertContains($action, $actions, $name);
      }
      Assert::assertCount(1, $audit->filter('[data-cs-impersonator]'));
    }
  }

  public function nobodyElseCan(FunctionalTester $I): void
  {
    $browser = $this->login('user');
    Assert::assertCount(0, $browser->request('GET', self::BASE_URL.'/admin')->filter('a[href$="/admin/user"]'));
    foreach (['/admin/user', '/admin/user/autocomplete', '/admin/user/'.$this->users['admin']->getUuid()] as $path) {
      $browser->request('GET', self::BASE_URL.$path);
      Assert::assertSame(403, $browser->getResponse()->getStatusCode(), $path);
    }

    // An administrator, without the token of the form, by its URL, or as another administrator.
    $browser = $this->login('admin');
    $form = $this->accounts($browser)->filter('form[action="/admin/impersonation"]')->form();
    $target = $this->users['user']->getUserIdentifier();
    $browser->request('POST', self::BASE_URL.'/admin/impersonation', ['_switch_user' => $target]);
    Assert::assertSame(403, $browser->getResponse()->getStatusCode());
    $browser->request('GET', self::BASE_URL.'/admin/impersonation?_switch_user='.$target);
    Assert::assertSame(405, $browser->getResponse()->getStatusCode());
    foreach ([$this->users['other-admin']->getUserIdentifier(), 'nobody@example.test'] as $refused) {
      $browser->submit($form, ['_switch_user' => $refused]);
      Assert::assertSame(403, $browser->getResponse()->getStatusCode(), $refused);
    }
    Assert::assertCount(0, $browser->request('GET', self::BASE_URL.'/admin')->filter('[data-cs-impersonation]'));

    // Revoked while signed in as someone else: signed out.
    $browser->submit($form, ['_switch_user' => $target]);
    Assert::assertCount(1, $browser->request('GET', self::BASE_URL.'/admin')->filter('[data-cs-impersonation]'));
    $this->administrator('admin', true);
    $browser->request('GET', self::BASE_URL.'/admin/source-group');
    Assert::assertStringEndsWith('/login', $browser->getRequest()->getUri());
    $browser->request('GET', self::BASE_URL.'/admin');
    Assert::assertStringEndsWith('/login', $browser->getRequest()->getUri());
  }

  public function theMenuLogsOut(FunctionalTester $I): void
  {
    $browser = $this->login('user');
    $page = $browser->request('GET', self::BASE_URL.'/admin');
    Assert::assertCount(0, $page->filter('a[href*="/logout"]'), 'A link would be a GET, refused.');
    $browser->submit($page->filter('form[data-cs-logout]')->form());
    Assert::assertSame(200, $browser->getResponse()->getStatusCode());
    Assert::assertStringEndsWith('/login', $browser->getRequest()->getUri());
    $browser->request('GET', self::BASE_URL.'/admin');
    Assert::assertStringEndsWith('/login', $browser->getRequest()->getUri());
  }

  private function accounts(HttpBrowser $browser): Crawler
  {
    return $browser->request('GET', self::BASE_URL.'/admin/user?query='.$this->marker);
  }

  private function administrator(string $name, bool $revoke = false): void
  {
    $command = new CommandTester((new Application($this->kernel))->find('app:user:administrator'));
    Assert::assertSame(0, $command->execute(['email' => $this->users[$name]->getUserIdentifier()] + ($revoke ? ['--revoke' => true] : [])));
  }

  private function login(string $name): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $this->users[$name]->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
