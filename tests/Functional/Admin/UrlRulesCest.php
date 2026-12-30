<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Organization;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\WebJourney;
use App\Http\UrlBlocklist;
use App\Journey\JourneyRunner;
use App\Kernel;
use App\Repository\ApiTokenRepository;
use App\Repository\UrlRuleRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Psr\Log\NullLogger;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;
use Tests\Support\FunctionalTester;

/** Addresses blocked by an application administrator, an organization's owner, for all or for a group. */
final class UrlRulesCest
{
  private const string BASE_URL = 'http://nginx';
  private const string PASSWORD = 'cheqgaps-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private string $marker;
  /** @var array<string, User> */
  private array $users = [];
  private Organization $organization;
  private Team $team;
  /** @var list<Organization> owned by the users who may not touch the first one, so that they have the page and its token */
  private array $others = [];
  /** @var array<string, SourceGroup> */
  private array $groups = [];
  /** @var array<string, Source> */
  private array $sources = [];

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $this->marker = 'blocked-'.bin2hex(random_bytes(6));
    foreach (['administrator', 'owner', 'admin', 'stranger', 'member', 'teammate'] as $role) {
      $this->users[$role] = new User("$this->marker-$role@example.test");
      $this->users[$role]->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $this->manager->persist($this->users[$role]);
    }
    $this->users['administrator']->setAdministrator(true);
    $this->others = [];
    $this->organization = new Organization("$this->marker-org", $this->users['owner']);
    $this->organization->addMember($this->users['admin']);
    $this->team = new Team("$this->marker-team", $this->organization);
    $this->organization->addMember($this->users['member']);
    $this->manager->persist($this->organization);
    $this->team->addMember($this->users['teammate']);
    $this->manager->persist($this->team);
    foreach (['admin', 'stranger'] as $role) {
      $this->manager->persist($this->others[] = new Organization("$this->marker-$role-org", $this->users[$role]));
    }
    foreach (['whole', 'team', 'personal'] as $name) {
      $group = (new SourceGroup())->setName("$this->marker-$name");
      $group->setOwner($this->users[$name === 'personal' ? 'stranger' : 'owner']);
      match ($name) {
        'whole' => $group->shareWith($this->organization),
        'team' => $group->assignToTeam($this->team),
        default => null,
      };
      $source = (new Source())->setLabel("$this->marker-$name-source")->setTypeCode('JSON_URL')->setMethod('GET')->setUrl("https://api.$this->marker.invalid/$name");
      $group->addSource($source);
      $this->manager->persist($group);
      $this->manager->persist($source);
      [$this->groups[$name], $this->sources[$name]] = [$group, $source];
    }
    $this->manager->flush();
    $this->connection->update('organization_member', ['role' => 'admin'], ['organization_id' => $this->organization->getId(), 'user_id' => $this->users['admin']->getId()]);
  }

  public function _after(): void
  {
    $ids = array_map(static fn (User $user): int => (int) $user->getId(), $this->users);
    $this->connection->executeStatement('DELETE FROM url_rule WHERE created_by_id IN ('.implode(',', $ids).')');
    foreach ($this->groups as $group) {
      $this->connection->delete('source', ['source_group_id' => $group->getId()]);
      $this->connection->delete('source_group', ['id' => $group->getId()]);
    }
    $this->connection->delete('team', ['id' => $this->team->getId()]);
    foreach ([$this->organization, ...$this->others] as $organization) {
      $this->connection->delete('organization', ['id' => $organization->getId()]);
    }
    foreach ($ids as $id) {
      $this->connection->delete('app_user', ['id' => $id]);
    }
    $this->kernel->shutdown();
  }

  public function eachRuleIsForItsScope(FunctionalTester $I): void
  {
    $own = ['organization-'.$this->organization->getUuid(), 'team-'.$this->team->getUuid()];
    $owner = $this->login('owner');
    // Their choices: the whole organization, chosen, then its group; never everyone.
    $form = $this->form($owner);
    Assert::assertSame($own, $form['UrlRule[scope]']->availableOptionValues());
    Assert::assertSame($own[0], $form['UrlRule[scope]']->getValue());
    // The page of a group proposes it.
    $team = $owner->request('GET', self::BASE_URL.'/admin/organizations/teams/'.$this->team->getUuid());
    Assert::assertSame($own[1], $owner->click($team->filter('a[href*="/url-rules/new"]')->link())->filter('form[name="UrlRule"]')->form()['UrlRule[scope]']->getValue());

    // Wrong, then right, for the group only.
    $error = $owner->submit($form, ['UrlRule[kind]' => 'pattern', 'UrlRule[value]' => 'no-star.test']);
    Assert::assertSame(422, $owner->getResponse()->getStatusCode());
    Assert::assertStringContainsString('au moins un « * »', $error->filter('form[name="UrlRule"]')->text());
    $this->add($owner, $own[1], 'pattern', "*.$this->marker.invalid", 'Accord manquant');
    Assert::assertSame(['team'], $this->blocked());
    // Twice the same is refused.
    $owner->submit($this->form($owner), ['UrlRule[kind]' => 'pattern', 'UrlRule[value]' => "https://*.$this->marker.INVALID", 'UrlRule[scope]' => $own[1]]);
    Assert::assertSame(422, $owner->getResponse()->getStatusCode());

    // The capture says who blocks it and why.
    $text = $this->capture($owner, 'team');
    Assert::assertStringContainsString("adresse interdite par le groupe $this->marker-team", $text);
    Assert::assertStringContainsString('Accord manquant', $text);
    Assert::assertStringNotContainsString('adresse interdite', $this->capture($owner, 'whole'));

    // The whole organization, then everyone, by an administrator, who may choose a group too.
    $this->add($owner, $own[0], 'url', "https://api.$this->marker.invalid/whole");
    Assert::assertSame(['whole', 'team'], $this->blocked());
    $administrator = $this->login('administrator');
    $form = $this->form($administrator);
    Assert::assertSame('everyone', $form['UrlRule[scope]']->getValue());
    Assert::assertSame([], array_diff($own, $form['UrlRule[scope]']->availableOptionValues()));
    $this->add($administrator, $own[1], 'url', "other.$this->marker.invalid/x");
    $this->add($administrator, 'everyone', 'domain', "https://$this->marker.invalid/");
    Assert::assertSame(['whole', 'team', 'personal'], $this->blocked());
    $stranger = $this->login('stranger');
    Assert::assertStringContainsString('interdite par l’administrateur de l’application', $this->capture($stranger, 'personal'));

    // Saving a source is refused too, in the form and through the API.
    $form = $stranger->request('GET', self::BASE_URL.'/admin/source/'.$this->sources['personal']->getUuid().'/edit')->filter('form[name="Source"]')->form();
    $refused = $stranger->submit($form, ['Source[label]' => "$this->marker-changed"]);
    Assert::assertStringContainsString('adresse interdite', $refused->filter('form[name="Source"]')->text());
    Assert::assertSame("$this->marker-personal-source", $this->connection->fetchOne('SELECT label FROM source WHERE id = ?', [$this->sources['personal']->getId()]));
    $key = (new ApiTokenRepository($this->connection))->create((int) $this->users['stranger']->getId(), 'test', 90)['token'];
    foreach (["https://www.$this->marker.invalid/" => 422, 'https://allowed.invalid/' => 201] as $url => $status) {
      $response = HttpClient::create()->request('POST', self::BASE_URL.'/api/v1/sources', [
        'auth_bearer' => $key,
        'json' => ['collection_id' => $this->groups['personal']->getUuid(), 'label' => 'x', 'url' => $url],
      ]);
      Assert::assertSame($status, $response->getStatusCode(), $response->getContent(false));
    }

    // Changed, then deleted: the address is allowed again.
    $rule = $this->rule("$this->marker.invalid");
    $administrator->submit($administrator->request('GET', self::BASE_URL."/admin/url-rules/$rule/edit")->filter('form[name="UrlRule"]')->form(), ['UrlRule[scope]' => $own[0]]);
    Assert::assertSame(['whole', 'team'], $this->blocked());
    $this->delete($administrator, $rule);
    Assert::assertFalse($this->connection->fetchOne('SELECT id FROM url_rule WHERE uuid = ?', [$rule]));
    foreach (['added' => 3, 'updated' => 1, 'removed' => 1] as $action => $count) {
      Assert::assertSame($count, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ? AND organization_id = ?', ["url_rule.$action", $this->organization->getId()]), $action);
    }
  }

  public function theListIsLikeTheOthersAndHeldToTheUser(FunctionalTester $I): void
  {
    // More than a page for the organization.
    for ($index = 1; $index <= 25; ++$index) {
      $this->connection->insert('url_rule', [
        'organization_id' => $this->organization->getId(), 'team_id' => $index === 1 ? $this->team->getId() : null, 'kind' => $index <= 3 ? 'url' : 'domain',
        'value' => sprintf('n%02d.%s.invalid', $index, $this->marker).($index <= 3 ? '/' : ''), 'created_by_id' => $this->users['owner']->getId(), 'created_at' => '2026-01-01 00:00:00',
      ]);
    }
    $owner = $this->login('owner');
    $values = static fn (string $query = ''): int => $owner->request('GET', self::BASE_URL.'/admin/url-rules'.$query)->filter('table.datagrid tbody tr[data-id]')->count();
    Assert::assertSame(20, $values());
    $page = $owner->getCrawler();
    Assert::assertSame(1, $page->filter('a[href*="/admin/url-rules/new"]')->count());
    Assert::assertGreaterThan(0, $page->filter('.list-pagination a[href*="page=2"]')->count());
    Assert::assertSame(5, $values('?page=2'));
    $filter = static fn (string $name, string|int $value): string => '?'.http_build_query(['filters' => [$name => ['comparison' => '=', 'value' => $value]]]);
    Assert::assertSame(3, $values($filter('kind', 'url')));
    Assert::assertSame(1, $values($filter('team', $this->team->getUuid())));
    Assert::assertSame(20, $values($filter('organization', $this->organization->getUuid())));
    Assert::assertSame(1, $values('?query=n07'));

    // Someone who owns another organization has the page, without these rules nor their filters.
    $rule = $this->rule("n04.$this->marker.invalid");
    // Its admin reads them all, without changing them.
    foreach (['admin' => 20, 'stranger' => 0] as $role => $listed) {
      $browser = $this->login($role);
      $list = $browser->request('GET', self::BASE_URL.'/admin/url-rules');
      Assert::assertSame(200, $browser->getResponse()->getStatusCode(), $role);
      Assert::assertCount($listed, $list->filter('table.datagrid tbody tr[data-id]'), $role);
      Assert::assertCount(0, $list->filter('table.datagrid a[href*="/edit"], table.datagrid [formaction*="/delete"]'), $role);
      // Their own organization, and this one for its admin only, with its group.
      $options = static fn (string $name): array => array_values(array_diff($list->filter("select[name=\"filters[$name][value]\"] option")->extract(['_text']), ['', 'Aucun(e)']));
      Assert::assertSame($listed > 0 ? ["$this->marker-admin-org", "$this->marker-org"] : ["$this->marker-stranger-org"], $options('organization'), $role);
      Assert::assertSame($listed > 0 ? ["$this->marker-org › $this->marker-team"] : [], $options('team'), $role);
      foreach (['' => $listed > 0 ? 200 : 404, '/edit' => 404] as $path => $status) {
        $browser->request('GET', self::BASE_URL."/admin/url-rules/$rule$path");
        Assert::assertSame($status, $browser->getResponse()->getStatusCode(), "$role $path");
      }
      // With valid tokens: only the right is missing.
      $form = $this->form($browser);
      Assert::assertSame(['organization-'.$this->others[$role === 'admin' ? 0 : 1]->getUuid()], $form['UrlRule[scope]']->availableOptionValues());
      $before = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM url_rule');
      foreach (['everyone', 'organization-'.$this->organization->getUuid(), 'team-'.$this->team->getUuid()] as $scope) {
        $browser->request('POST', $form->getUri(), ['UrlRule' => ['scope' => $scope, 'kind' => 'domain', 'value' => "x.$this->marker.invalid"] + $form->getPhpValues()['UrlRule']] + $form->getPhpValues());
        Assert::assertSame(422, $browser->getResponse()->getStatusCode(), "$role $scope");
      }
      Assert::assertSame($before, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM url_rule'), $role);
      $this->add($browser, 'organization-'.$this->others[$role === 'admin' ? 0 : 1]->getUuid(), 'domain', "$role.$this->marker.invalid");
      $token = $browser->request('GET', self::BASE_URL.'/admin/url-rules')->filter('input[name="token"]')->first()->attr('value');
      $browser->request('POST', self::BASE_URL."/admin/url-rules/$rule/delete", ['token' => $token]);
      Assert::assertSame(404, $browser->getResponse()->getStatusCode(), $role);
      Assert::assertNotFalse($this->connection->fetchOne('SELECT id FROM url_rule WHERE uuid = ?', [$rule]), $role);
    }
    // Members read the organization's rules, and those of their groups only.
    $teamRule = $this->rule("n01.$this->marker.invalid/");
    foreach (['member' => [24, 404], 'teammate' => [25, 200]] as $role => [$total, $status]) {
      $browser = $this->login($role);
      $list = $browser->request('GET', self::BASE_URL.'/admin/url-rules');
      Assert::assertCount($total - 20, $browser->request('GET', self::BASE_URL.'/admin/url-rules?page=2')->filter('table.datagrid tbody tr[data-id]'), $role);
      Assert::assertCount(0, $list->filter('.content a[href*="/url-rules/new"], .content a[href*="/edit"], .form-batch-checkbox'), $role);
      Assert::assertGreaterThan(0, $list->filter('#main-menu a[href$="/admin/url-rules"], .main-sidebar a[href*="/admin/url-rules"], aside a[href*="/admin/url-rules"]')->count(), $role);
      foreach (["$rule" => 200, "$teamRule" => $status, 'new' => 404, "$rule/edit" => 404] as $path => $expected) {
        $page = $browser->request('GET', self::BASE_URL.'/admin/url-rules/'.$path);
        Assert::assertSame($expected, $browser->getResponse()->getStatusCode(), "$role $path");
        Assert::assertCount(0, $page->filter('[formaction*="/delete"]'), "$role $path");
      }
    }
    $page = $browser->request('GET', self::BASE_URL.'/admin/organizations/teams/'.$this->team->getUuid());
    Assert::assertCount(1, $page->filter('.cs-org a[href*="/url-rules?"]'));
    Assert::assertCount(0, $page->filter('.cs-org a[href*="/url-rules/new"]'));
    // Someone in no organization has no such page.
    $browser = $this->login('stranger');
    foreach ($this->others as $organization) {
      $this->connection->executeStatement('UPDATE organization SET owner_id = ? WHERE id = ?', [$this->users['administrator']->getId(), $organization->getId()]);
    }
    $browser->request('GET', self::BASE_URL.'/admin/url-rules');
    Assert::assertSame(404, $browser->getResponse()->getStatusCode());
  }

  /** In the real browser: the address typed by the script, a link and a redirect. */
  public function aJourneyDoesNotOpenABlockedAddress(FunctionalTester $I): void
  {
    $port = random_int(20000, 40000);
    $site = sys_get_temp_dir()."/$this->marker.php";
    file_put_contents($site, '<?php $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
      if ($p === "/go") { header("Location: /secret", true, 302); exit; }
      echo "<title>$p</title><h1>page $p</h1><a id=link href=/secret>x</a>";');
    $server = new Process([PHP_BINARY, '-S', "0.0.0.0:$port", $site]);
    $server->start();
    $server->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'started'));
    $rules = new UrlRuleRepository($this->connection);
    $this->connection->insert('url_rule', ['organization_id' => $this->organization->getId(), 'kind' => 'pattern', 'value' => "php:$port/secret*", 'created_by_id' => $this->users['owner']->getId(), 'created_at' => '2026-01-01 00:00:00']);
    $runner = new JourneyRunner(codecept_root_dir(), new NullLogger(), $_SERVER['JOURNEY_BROWSER_URL'] ?? 'ws://browser:3000/', null, blocklist: new UrlBlocklist($rules));
    $source = $this->sources['whole']->setTypeCode('WEB_PAGE')->setUrl("http://php:$port/");
    $run = static function (string $script) use ($runner, $source): array {
      $titles = [];
      $result = $runner->run((new WebJourney())->setSource($source)->setScript($script), static function (array $step) use (&$titles): void {
        $titles[] = $step['title'] ?? '';
      });

      return [$result['status'], $result['error'], in_array('/secret', $titles, true)];
    };
    try {
      Assert::assertSame(['passed', null, false], $run('page.goto("/open");'));
      foreach ([
        'page.goto("/secret");',
        // Its code catching the error changes nothing.
        'try { page.goto("/secret"); } catch (e) {}',
        'page.goto("/go");',
        'page.click("#link"); page.wait(300); page.text("h1");',
      ] as $script) {
        Assert::assertSame(['failed', 'journey.error.url_blocked', false], $run($script), $script);
      }
    } finally {
      $server->stop(0);
      unlink($site);
    }
  }

  /** @return list<string> the collections whose source is blocked */
  private function blocked(): array
  {
    $blocklist = new UrlBlocklist(new UrlRuleRepository($this->connection));

    return array_keys(array_filter($this->sources, static fn (Source $source): bool => $blocklist->ruleAgainst($source) !== null));
  }

  private function rule(string $value): string
  {
    return $this->connection->fetchOne('SELECT uuid FROM url_rule WHERE value = ?', [$value]);
  }

  private function form(HttpBrowser $browser): Form
  {
    return $browser->request('GET', self::BASE_URL.'/admin/url-rules/new')->filter('form[name="UrlRule"]')->form();
  }

  private function add(HttpBrowser $browser, string $scope, string $kind, string $value, string $reason = ''): void
  {
    $before = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM url_rule');
    $page = $browser->submit($this->form($browser), ['UrlRule[scope]' => $scope, 'UrlRule[kind]' => $kind, 'UrlRule[value]' => $value, 'UrlRule[reason]' => $reason]);
    Assert::assertSame(200, $browser->getResponse()->getStatusCode(), $page->text());
    Assert::assertSame($before + 1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM url_rule'));
  }

  private function delete(HttpBrowser $browser, string $rule): void
  {
    $token = $browser->request('GET', self::BASE_URL."/admin/url-rules/$rule")->filter('input[name="token"]')->first()->attr('value');
    $browser->request('POST', self::BASE_URL."/admin/url-rules/$rule/delete", ['token' => $token]);
  }

  private function capture(HttpBrowser $browser, string $name): string
  {
    $page = $browser->request('GET', self::BASE_URL.'/admin/source/'.$this->sources[$name]->getUuid());
    $token = $page->filter('form[action*="/test-endpoint"] input[name="_token"]')->first()->attr('value');

    return $browser->request('POST', self::BASE_URL.'/admin/source/'.$this->sources[$name]->getUuid().'/create-snapshot', ['_token' => $token])->text();
  }

  private function login(string $role): HttpBrowser
  {
    $browser = new HttpBrowser(HttpClient::create());
    $browser->submit($browser->request('GET', self::BASE_URL.'/login')->filter('form')->form([
      '_username' => $this->users[$role]->getUserIdentifier(),
      '_password' => self::PASSWORD,
    ]));

    return $browser;
  }
}
