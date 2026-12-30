<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\CaptureSchedule;
use App\Entity\Comparison;
use App\Entity\Environment;
use App\Entity\Organization;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Factory\ComparisonFactory;
use App\Factory\SnapshotFactory;
use App\Kernel;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/** The current organization and environment: what they narrow, and that they last from one sign-in to the next. */
final class WorkspaceCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'cheqgaps-test-password';
  private const LISTS = ['source-group', 'source', 'environment', 'tag', 'web-journey', 'snapshot', 'source-group-snapshot', 'comparison', 'source-group-comparison', 'scenario', 'capture-schedule', 'organization'];

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private string $marker;
  /** @var array<string, User> */
  private array $users = [];
  /** @var array<string, Organization> */
  private array $organizations = [];
  /** @var array<string, Environment> */
  private array $environments = [];
  /** @var array<string, SourceGroup> */
  private array $groups = [];
  /** @var array<string, Source> */
  private array $sources = [];
  /** @var array<string, Snapshot> */
  private array $snapshots = [];
  /** @var array<string, Comparison> */
  private array $comparisons = [];

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $this->marker = 'workspace-'.bin2hex(random_bytes(6));
    foreach (['member', 'outsider', 'administrator'] as $name) {
      $this->users[$name] = new User("$this->marker-$name@example.test");
      $this->users[$name]->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $this->manager->persist($this->users[$name]);
    }
    // The member owns alpha, takes part in beta, and has nothing to do with gamma.
    foreach (['alpha' => 'member', 'beta' => 'outsider', 'gamma' => 'outsider'] as $name => $owner) {
      $this->manager->persist($this->organizations[$name] = new Organization("$this->marker-$name", $this->users[$owner]));
    }
    $this->organizations['beta']->addMember($this->users['member']);
    foreach (['staging' => 'alpha', 'prod' => 'alpha', 'remote' => 'beta', 'mine' => null] as $name => $organization) {
      $this->environments[$name] = (new Environment())->setName($name)->setOwner($this->users['member'])
        ->setOrganization($organization === null ? null : $this->organizations[$organization]);
      $this->manager->persist($this->environments[$name]);
    }
    foreach (['alpha', 'beta', 'private'] as $name) {
      $this->groups[$name] = (new SourceGroup())->setName("$this->marker-$name-collection");
      $this->groups[$name]->setOwner($this->users['member']);
      $this->groups[$name]->shareWith($this->organizations[$name] ?? null);
      $this->sources[$name] = (new Source())->setLabel("$this->marker-$name-source")->setUrl('https://example.test/items');
      $this->groups[$name]->addSource($this->sources[$name]);
      $this->manager->persist($this->groups[$name]);
      $this->manager->persist($this->sources[$name]);
    }
    foreach (['staging' => 'alpha', 'staging2' => 'alpha', 'prod' => 'alpha', 'prod2' => 'alpha', 'remote' => 'beta', 'remote2' => 'beta'] as $name => $source) {
      $this->snapshots[$name] = (new SnapshotFactory())->create($this->sources[$source])->setEnvironment($this->environments[rtrim($name, '2')]);
      $this->snapshots[$name]->setData([])->setRawData('{}');
      $this->manager->persist($this->snapshots[$name]);
    }
    foreach (['staging' => ['staging', 'staging2'], 'prod' => ['prod', 'prod2'], 'both' => ['staging', 'prod'], 'remote' => ['remote', 'remote2']] as $name => [$first, $second]) {
      $this->comparisons[$name] = (new ComparisonFactory())->create($this->snapshots[$first], $this->snapshots[$second])
        ->setSource($this->snapshots[$first]->getSource())->setReason("$this->marker-$name-comparison");
      $this->manager->persist($this->comparisons[$name]);
    }
    foreach (['alpha', 'beta'] as $name) {
      // Compared with the other organization's source: its link must still resolve.
      $schedule = (new CaptureSchedule())->setOwner($this->users['member'])->setName("$this->marker-$name-schedule")->setEnabled(false)
        ->setTargetType(CaptureSchedule::TARGET_SOURCE)->setSource($this->sources[$name])
        ->setComparisonMode(CaptureSchedule::COMPARE_SOURCE)->setComparedSource($this->sources[$name === 'alpha' ? 'beta' : 'alpha']);
      $this->manager->persist($schedule);
    }
    $this->manager->flush();
  }

  public function _after(): void
  {
    $users = [array_map(static fn (User $user): int => (int) $user->getId(), array_values($this->users))];
    $in = [ArrayParameterType::INTEGER];
    $this->connection->executeStatement('DELETE FROM audit_log WHERE actor_id IN (?)', $users, $in);
    $this->connection->executeStatement('DELETE FROM capture_schedule WHERE owner_id IN (?)', $users, $in);
    $owned = 'SELECT s.id FROM source s JOIN source_group g ON g.id = s.source_group_id WHERE g.owner_id IN (?)';
    $this->connection->executeStatement("DELETE FROM comparison WHERE source_id IN ($owned)", $users, $in);
    $this->connection->executeStatement("DELETE FROM snapshot WHERE source_id IN ($owned)", $users, $in);
    $this->connection->executeStatement("DELETE FROM source WHERE id IN ($owned)", $users, $in);
    foreach (['source_group', 'environment', 'organization'] as $table) {
      $this->connection->executeStatement("DELETE FROM $table WHERE owner_id IN (?)", $users, $in);
    }
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?)', $users, $in);
    $this->kernel->shutdown();
  }

  public function theOrganizationNarrowsTheAdminAndLastsUntilTheNextSignIn(FunctionalTester $I): void
  {
    $client = $this->login();
    // Nothing chosen: everything, as before.
    Assert::assertSame(['alpha', 'beta', 'private'], $this->listed($client, 'source-group', 'collection'));

    $this->choose($client, 'organization', 'alpha');
    foreach (self::LISTS as $list) {
      $client->request('GET', self::BASE_URL."/admin/$list");
      Assert::assertSame(200, $client->getResponse()->getStatusCode(), $list);
    }
    Assert::assertSame(['alpha'], $this->listed($client, 'source-group', 'collection'));
    Assert::assertSame(['alpha'], $this->listed($client, 'source', 'source'));
    Assert::assertSame(['alpha'], $this->listed($client, 'capture-schedule', 'schedule'));
    Assert::assertSame(['both', 'prod', 'staging'], $this->listed($client, 'comparison', 'comparison'));

    // The home page counts the same: the sources of alpha, four captures.
    $home = $client->request('GET', self::BASE_URL.'/admin');
    Assert::assertSame('1', $home->filter('.cs-kpi-sources .cs-kpi-value')->attr('data-cs-count'));
    Assert::assertSame('4', $home->filter('.cs-kpi-snapshots .cs-kpi-value')->attr('data-cs-count'));
    Assert::assertStringNotContainsString("$this->marker-beta-source", $home->html());

    // The forms offer its collections, and propose it for a new one.
    $groups = $client->request('GET', self::BASE_URL.'/admin/source/new')->filter('form[name="Source"]')->form()['Source[sourceGroup]']->availableOptionValues();
    Assert::assertContains((string) $this->groups['alpha']->getUuid(), $groups);
    Assert::assertNotContains((string) $this->groups['beta']->getUuid(), $groups);
    $form = $client->request('GET', self::BASE_URL.'/admin/source-group/new')->filter('form[name="SourceGroup"]')->form();
    Assert::assertSame((string) $this->organizations['alpha']->getUuid(), $form['SourceGroup[organization]']->getValue());
    // Only those they administer: not beta, where they are a member.
    Assert::assertSame(['', (string) $this->organizations['alpha']->getUuid()], array_values($form['SourceGroup[organization]']->availableOptionValues()));
    $client->submit($form, ['SourceGroup[name]' => "$this->marker-created-collection"]);
    Assert::assertSame(['alpha', 'created'], $this->listed($client, 'source-group', 'collection'));

    // Signed in again, elsewhere: the same organization.
    $again = $this->login();
    Assert::assertStringContainsString("$this->marker-alpha", $this->selector($again, 'organization'));
    Assert::assertSame(['alpha', 'created'], $this->listed($again, 'source-group', 'collection'));

    $this->choose($again, 'organization', null);
    Assert::assertSame(['alpha', 'beta', 'created', 'private'], $this->listed($again, 'source-group', 'collection'));
  }

  public function theEnvironmentNarrowsCapturesAndComparisons(FunctionalTester $I): void
  {
    $client = $this->login();
    $this->choose($client, 'organization', 'alpha');
    // The organization's and the user's own.
    $offered = $client->request('GET', self::BASE_URL.'/admin')->filter('[data-cs-workspace="environment"] button[name="environment"]')->extract(['value']);
    $offered = array_values(array_unique($offered));
    sort($offered);
    $expected = ['', ...array_map(fn (string $name): string => (string) $this->environments[$name]->getUuid(), ['mine', 'prod', 'staging'])];
    sort($expected);
    Assert::assertSame($expected, $offered);

    $this->choose($client, 'environment', 'staging');
    Assert::assertSame(['both', 'staging'], $this->listed($client, 'comparison', 'comparison'));
    Assert::assertSame('2', $client->request('GET', self::BASE_URL.'/admin')->filter('.cs-kpi-snapshots .cs-kpi-value')->attr('data-cs-count'));
    // Sources belong to no environment.
    Assert::assertSame(['alpha'], $this->listed($client, 'source', 'source'));
    // Proposed for what is captured next.
    $staging = (string) $this->environments['staging']->getUuid();
    Assert::assertSame($staging, $client->request('GET', self::BASE_URL.'/admin/snapshot/capture')->filter('#capture-environment option[selected]')->attr('value'));
    Assert::assertSame($staging, $client->request('GET', self::BASE_URL.'/admin/source-group-snapshot/new')->filter('form[name="SourceGroupSnapshot"]')->form()['SourceGroupSnapshot[environment]']->getValue());
    Assert::assertSame($staging, $client->request('GET', self::BASE_URL.'/admin/capture-schedule/new')->filter('form[name="CaptureSchedule"]')->form()['CaptureSchedule[environment]']->getValue());
    // Used by the buttons that name none; the host does not exist, the environment still shows.
    $test = $client->request('GET', self::BASE_URL.'/admin/source/'.$this->sources['alpha']->getUuid())->filter('form[action*="/test-endpoint"], button[formaction*="/test-endpoint"]')->first();
    $client->request('POST', self::BASE_URL.'/admin/source/'.$this->sources['alpha']->getUuid().'/test-endpoint', ['_token' => $test->filter('input[name="_token"]')->attr('value')]);
    Assert::assertStringContainsString('staging', $client->getCrawler()->filter('[data-cs-test-environment]')->text());

    // Both last, and another organization leaves out the environment of the former one.
    $again = $this->login();
    Assert::assertStringContainsString('staging', $this->selector($again, 'environment'));
    $this->choose($again, 'organization', 'beta');
    Assert::assertSame([$this->organizations['beta']->getId(), null], $this->saved());
    Assert::assertSame(['remote'], $this->listed($again, 'comparison', 'comparison'));
  }

  public function whatIsOutsideStillOpensFromALink(FunctionalTester $I): void
  {
    $client = $this->login();
    $this->choose($client, 'organization', 'alpha');
    $notice = static fn (string $path): int => $client->request('GET', self::BASE_URL.$path)->filter('.cs-workspace-outside')->count();
    $beta = $this->sources['beta']->getUuid();
    Assert::assertSame(0, $notice('/admin/source/'.$this->sources['alpha']->getUuid()));
    Assert::assertSame(1, $notice("/admin/source/$beta"));
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    // Its captures, and a form opened from it.
    Assert::assertSame(1, $notice("/admin/snapshot?filters[source][comparison]=%3D&filters[source][value]=$beta"));
    Assert::assertCount(2, $client->getCrawler()->filter('tbody tr[data-id]'));
    Assert::assertSame($beta, $client->request('GET', self::BASE_URL."/admin/snapshot/capture?source=$beta")->filter('#capture-source option[selected]')->attr('value'));
  }

  public function onlyWhatTheUserHasAccessToCanBeChosen(FunctionalTester $I): void
  {
    $client = $this->login();
    $token = $client->request('GET', self::BASE_URL.'/admin')->filter('[data-cs-workspace] input[name="_token"]')->attr('value');
    $post = function (array $values) use ($client): void {
      $client->followRedirects(false);
      $client->request('POST', self::BASE_URL.'/admin/workspace', $values);
    };
    $post(['_token' => $token, 'organization' => (string) $this->organizations['gamma']->getUuid(), 'environment' => 'x']);
    Assert::assertSame([null, null], $this->saved());
    $post(['_token' => 'wrong', 'organization' => (string) $this->organizations['alpha']->getUuid()]);
    Assert::assertGreaterThanOrEqual(400, $client->getInternalResponse()->getStatusCode());
    Assert::assertSame([null, null], $this->saved());

    // Back to the admin only.
    foreach (['https://evil.test/' => '/admin', '//evil.test' => '/admin', '/admin.evil.test' => '/admin', '/admin/source?page=2' => '/admin/source?page=2'] as $return => $expected) {
      $post(['_token' => $token, 'organization' => (string) $this->organizations['beta']->getUuid(), 'return' => $return]);
      Assert::assertSame($expected, str_replace(self::BASE_URL, '', (string) $client->getInternalResponse()->getHeader('Location')));
    }
    $client->followRedirects(true);
    Assert::assertSame(['beta'], $this->listed($client, 'source', 'source'));

    // Out of the organization, their choice no longer applies.
    $this->connection->delete('organization_member', ['organization_id' => $this->organizations['beta']->getId(), 'user_id' => $this->users['member']->getId()]);
    Assert::assertSame(['alpha', 'beta', 'private'], $this->listed($client, 'source', 'source'));
  }

  /** Without belonging to any: every organization and what it holds, but no personal environment. */
  public function anApplicationAdministratorChoosesAnyOrganization(FunctionalTester $I): void
  {
    $this->users['administrator']->setAdministrator(true);
    $this->manager->flush();
    $client = $this->login('administrator');
    $this->choose($client, 'organization', 'alpha');
    $offered = $client->request('GET', self::BASE_URL.'/admin')->filter('[data-cs-workspace="environment"] button[name="environment"]')->extract(['value']);
    foreach (['staging' => true, 'prod' => true, 'remote' => false, 'mine' => false] as $name => $expected) {
      Assert::assertSame($expected, in_array((string) $this->environments[$name]->getUuid(), $offered, true), $name);
    }
    $this->choose($client, 'environment', 'staging');
    Assert::assertSame([$this->organizations['alpha']->getId(), $this->environments['staging']->getId()], $this->saved('administrator'));
    foreach (self::LISTS as $list) {
      $client->request('GET', self::BASE_URL."/admin/$list");
      Assert::assertSame(200, $client->getResponse()->getStatusCode(), $list);
    }
    Assert::assertSame(['alpha'], $this->listed($client, 'source-group', 'collection'));

    // Both are proposed in the forms, and a new collection goes to the organization.
    $staging = (string) $this->environments['staging']->getUuid();
    Assert::assertSame($staging, $client->request('GET', self::BASE_URL.'/admin/capture-schedule/new')->filter('form[name="CaptureSchedule"]')->form()['CaptureSchedule[environment]']->getValue());
    $alpha = (string) $this->organizations['alpha']->getUuid();
    Assert::assertSame($alpha, $client->request('GET', self::BASE_URL.'/admin/environment/new')->filter('form[name="Environment"]')->form()['Environment[organization]']->getValue());
    $form = $client->request('GET', self::BASE_URL.'/admin/source-group/new')->filter('form[name="SourceGroup"]')->form();
    Assert::assertSame($alpha, $form['SourceGroup[organization]']->getValue());
    $client->submit($form, ['SourceGroup[name]' => "$this->marker-supervised-collection"]);
    Assert::assertSame(['alpha', 'supervised'], $this->listed($client, 'source-group', 'collection'));

    // The environment itself opens; the member's own does not.
    foreach (['staging' => 200, 'mine' => 404] as $name => $status) {
      $client->request('GET', self::BASE_URL.'/admin/environment/'.$this->environments[$name]->getUuid());
      Assert::assertSame($status, $client->getResponse()->getStatusCode(), $name);
    }

    // The status withdrawn, the choice no longer applies.
    $this->users['administrator']->setAdministrator(false);
    $this->manager->flush();
    $again = $this->login('administrator');
    Assert::assertCount(0, $again->request('GET', self::BASE_URL.'/admin')->filter('[data-cs-workspace="organization"]'));
  }

  private function choose(HttpBrowser $client, string $name, ?string $value): void
  {
    $id = $value === null ? '' : ($name === 'organization' ? $this->organizations : $this->environments)[$value]->getUuid();
    $button = $client->request('GET', self::BASE_URL.'/admin')->filter('[data-cs-workspace="'.$name.'"] button[name="'.$name.'"][value="'.$id.'"]')->first();
    $client->submit($button->form());
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
  }

  private function selector(HttpBrowser $client, string $name): string
  {
    return $client->request('GET', self::BASE_URL.'/admin')->filter('[data-cs-workspace="'.$name.'"] .cs-workspace-trigger')->first()->text();
  }

  /** @return array{?int, ?int} */
  private function saved(string $user = 'member'): array
  {
    return array_values($this->connection->fetchAssociative('SELECT organization_id, environment_id FROM user_workspace WHERE user_id = ?', [$this->users[$user]->getId()]) ?: [null, null]);
  }

  /** @return list<string> the test's elements the list shows, by their short name */
  private function listed(HttpBrowser $client, string $list, string $kind): array
  {
    $text = $client->request('GET', self::BASE_URL."/admin/$list?pageSize=100")->filter('tbody')->text();
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    preg_match_all('/'.preg_quote($this->marker, '/').'-([a-z]+)-'.$kind.'\b/', $text, $matches);
    $names = array_values(array_unique($matches[1]));
    sort($names);

    return $names;
  }

  private function login(string $user = 'member'): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $this->users[$user]->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
