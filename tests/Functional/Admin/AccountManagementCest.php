<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\SourceGroup;
use App\Entity\User;
use App\Kernel;
use App\Repository\ApiTokenRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/** Application administrators disable, enable and delete accounts, one by one or several at once. */
final class AccountManagementCest
{
  private const string BASE_URL = 'http://nginx';
  private const string PASSWORD = 'cheqgaps-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private string $marker;
  /** @var array<string, User> */
  private array $users = [];
  /** @var array<string, int> */
  private array $ids = [];
  private SourceGroup $group;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $this->marker = 'accounts-'.bin2hex(random_bytes(6));
    foreach (['admin', 'other-admin', 'owner', 'user', 'second'] as $name) {
      $this->users[$name] = new User("$this->marker-$name@example.test");
      $this->users[$name]->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $this->users[$name]->setAdministrator(str_ends_with($name, 'admin'));
      $this->manager->persist($this->users[$name]);
    }
    $this->group = (new SourceGroup())->setName("$this->marker-collection");
    $this->group->setOwner($this->users['owner']);
    $this->manager->persist($this->group);
    $this->manager->flush();
    $this->ids = array_map(static fn (User $user): int => (int) $user->getId(), $this->users);
  }

  public function _after(): void
  {
    $ids = array_values($this->ids);
    $this->connection->executeStatement("DELETE FROM audit_log WHERE actor_id IN (:ids) OR (subject_type = 'user' AND subject_id IN (:ids))", ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
    $this->kernel->shutdown();
  }

  public function aDisabledAccountCannotBeUsed(FunctionalTester $I): void
  {
    $token = (new ApiTokenRepository($this->connection))->create($this->ids['user'], 'ci', 30)['token'];
    $api = static fn (): int => HttpClient::create()->request('GET', self::BASE_URL.'/api/v1/me', ['headers' => ['Authorization' => "Bearer $token"]])->getStatusCode();
    $open = $this->login('user');
    $open->request('GET', self::BASE_URL.'/admin');
    Assert::assertSame([self::BASE_URL.'/admin', 200], [$open->getRequest()->getUri(), $api()]);

    $browser = $this->login('admin');
    $page = $browser->submit($this->accounts($browser)->filter($this->action('user', 'disable'))->form());
    Assert::assertStringContainsString('Compte désactivé.', $page->text());
    Assert::assertStringContainsString('query='.$this->marker, $browser->getRequest()->getUri(), 'Back to the same list.');
    // The open session, the password and the token.
    $open->request('GET', self::BASE_URL.'/admin');
    Assert::assertStringEndsWith('/login', $open->getRequest()->getUri());
    Assert::assertStringContainsString('Ce compte est désactivé', $this->login('user')->getCrawler()->text());
    Assert::assertSame(401, $api());
    $page = $this->accounts($browser);
    Assert::assertCount(1, $page->filter('form[action="/admin/impersonation"] input[value$="-second@example.test"]'));
    Assert::assertCount(0, $page->filter('form[action="/admin/impersonation"] input[value$="-user@example.test"]'), 'Nobody signs in as a disabled account.');

    $browser->submit($page->filter($this->action('user', 'enable'))->form());
    $this->login('user')->request('GET', self::BASE_URL.'/admin');
    Assert::assertSame(200, $api());
    Assert::assertSame(['account.disabled', 'account.enabled'], $this->connection->fetchFirstColumn('SELECT action FROM audit_log WHERE subject_id = ? AND actor_id = ? ORDER BY id', [$this->ids['user'], $this->ids['admin']]));
  }

  public function onlyAccountsWithoutSharedDataAreDeleted(FunctionalTester $I): void
  {
    (new ApiTokenRepository($this->connection))->create($this->ids['user'], 'ci', 30);
    $browser = $this->login('admin');
    $page = $browser->submit($this->accounts($browser)->filter($this->action('user', 'remove'))->form());
    Assert::assertStringContainsString('Compte supprimé.', $page->text());
    Assert::assertSame([0, 0], array_map(fn (string $sql): int => (int) $this->connection->fetchOne($sql, [$this->ids['user']]), ['SELECT COUNT(*) FROM app_user WHERE id = ?', 'SELECT COUNT(*) FROM api_token WHERE user_id = ?']));
    Assert::assertSame($this->users['user']->getUserIdentifier(), $this->connection->fetchOne("SELECT subject_label FROM audit_log WHERE action = 'account.deleted' AND subject_id = ?", [$this->ids['user']]));

    $page = $browser->submit($this->accounts($browser)->filter($this->action('owner', 'remove'))->form());
    Assert::assertStringContainsString('Non supprimé', $page->text());
    Assert::assertSame(['admin', 'other-admin', 'owner', 'second'], $this->names());
  }

  public function severalAccountsAtOnce(FunctionalTester $I): void
  {
    $browser = $this->login('admin');
    $page = $this->accounts($browser);
    Assert::assertCount(5, $page->filter('.form-batch-checkbox'));
    // Neither their own account nor another administrator's, even when posted.
    foreach (['admin', 'other-admin'] as $name) {
      Assert::assertCount(0, $page->filter($this->action($name, 'disable')));
      Assert::assertCount(0, $page->filter($this->action($name, 'remove')));
    }
    $result = $this->batch($browser, 'disable', array_keys($this->ids));
    Assert::assertStringContainsString('3 comptes désactivés.', $result->text());
    Assert::assertStringContainsString('Non modifié', $result->text());
    Assert::assertSame(['admin', 'other-admin'], $this->names('enabled'));

    Assert::assertStringContainsString('2 comptes réactivés.', $this->batch($browser, 'enable', ['user', 'second'])->text());
    Assert::assertSame(['admin', 'other-admin', 'second', 'user'], $this->names('enabled'));

    $result = $this->batch($browser, 'remove', array_keys($this->ids));
    Assert::assertStringContainsString('2 comptes supprimés.', $result->text());
    Assert::assertSame(['admin', 'other-admin', 'owner'], $this->names());

    // Without the token of that very action, or without being an administrator: nothing.
    $this->batch($browser, 'remove', ['owner'], 'x');
    Assert::assertSame(403, $browser->getResponse()->getStatusCode());
    $this->connection->update('app_user', ['enabled' => 'true'], ['id' => $this->ids['owner']]);
    $owner = $this->login('owner');
    $this->batch($owner, 'disable', ['owner'], 'x');
    Assert::assertSame(403, $owner->getResponse()->getStatusCode());
    Assert::assertSame(['admin', 'other-admin', 'owner'], $this->names('enabled'));
  }

  private function action(string $name, string $action): string
  {
    return sprintf('form[action*="/admin/user/%s/%s"] button', $this->users[$name]->getUuid(), $action);
  }

  /** @param list<string> $names */
  private function batch(HttpBrowser $browser, string $action, array $names, ?string $token = null): Crawler
  {
    // What EasyAdmin's script posts for the ticked rows.
    $token ??= $this->accounts($browser)->filter("[data-action-name=\"{$action}Selected\"]")->attr('data-action-csrf-token');

    return $browser->request('POST', self::BASE_URL."/admin/user/$action-selected", [
      'batchActionName' => $action.'Selected', 'entityFqcn' => User::class, 'batchActionUrl' => '', 'batchActionCsrfToken' => $token, 'batchActionEntityIds' => array_map(fn (string $name): string => $this->users[$name]->getUuid(), $names),
    ]);
  }

  /** @return list<string> the accounts left */
  private function names(string $condition = 'true'): array
  {
    $emails = $this->connection->fetchFirstColumn("SELECT email FROM app_user WHERE email LIKE ? AND $condition ORDER BY email", ["$this->marker-%"]);

    return array_map(fn (string $email): string => str_replace(["$this->marker-", '@example.test'], '', $email), $emails);
  }

  private function accounts(HttpBrowser $browser): Crawler
  {
    return $browser->request('GET', self::BASE_URL.'/admin/user?query='.$this->marker);
  }

  private function login(string $name): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $this->users[$name]->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
