<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Organization;
use App\Entity\Scenario;
use App\Entity\ScenarioStep;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
use App\Kernel;
use App\Organization\OrganizationRoles;
use App\Permission\Permissions;
use App\Permission\Restrictable;
use App\Permission\Scope;
use App\Repository\ApiTokenRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/** Who sees and edits collections, sources, captures and scenarios: inherited, or restricted to a group or the owner. */
final class PermissionsCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'cheqgaps-test-password';
  /** The organization's owner; the owner of the collection and its content; a member of the group, one of no group, one reading only. */
  private const USERS = ['boss', 'author', 'inside', 'outside', 'reader'];

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  /** @var array<string, User> */
  private array $users = [];
  /** @var array<string, string> */
  private array $tokens = [];
  private Organization $organization;
  private Team $team;
  private SourceGroup $group;
  private Source $source;
  private Snapshot $first;
  private Snapshot $second;
  private Snapshot $third;
  private Scenario $scenario;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'permissions-'.bin2hex(random_bytes(6));
    foreach (self::USERS as $name) {
      $this->users[$name] = new User("$marker-$name@example.test");
      $this->users[$name]->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $this->manager->persist($this->users[$name]);
    }
    $this->organization = new Organization("$marker-org", $this->users['boss']);
    foreach (['author', 'inside', 'outside', 'reader'] as $name) {
      $this->organization->addMember($this->users[$name]);
    }
    $this->team = new Team("$marker-team", $this->organization);
    foreach (['inside', 'reader'] as $name) {
      $this->team->addMember($this->users[$name]);
    }
    $this->group = (new SourceGroup())->setName("$marker-collection");
    $this->group->setOwner($this->users['author']);
    $this->group->shareWith($this->organization);
    $this->source = (new Source())->setLabel("$marker-source")->setUrl('https://example.test/products');
    $this->group->addSource($this->source);
    foreach (['first', 'second', 'third'] as $name) {
      $this->$name = (new Snapshot())->setSource($this->source)->setStatusCode(200);
    }
    $this->first->setRawData('{"id":1}')->setData(['id' => 1]);
    $this->second->sharePayloadOf($this->first);
    $this->third->sharePayloadOf($this->first);
    $this->scenario = (new Scenario())->setName("$marker-scenario")->setSourceGroup($this->group)->setOwner($this->users['author'])
      ->addStep((new ScenarioStep())->setKind(ScenarioStep::KIND_CAPTURE)->setSource($this->source));
    foreach ([$this->organization, $this->team, $this->group, $this->source, $this->first, $this->second, $this->third, $this->scenario] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
    $roles = new OrganizationRoles($this->connection);
    $roles->setRole($this->organization, $this->users['reader'], OrganizationRoles::VIEWER);
    $roles->setRole($this->team, $this->users['reader'], OrganizationRoles::VIEWER);
    $tokens = new ApiTokenRepository($this->connection);
    foreach (self::USERS as $name) {
      $this->tokens[$name] = $tokens->create((int) $this->users[$name]->getId(), 'ci', 30)['token'];
    }
  }

  public function _after(): void
  {
    $users = array_map(static fn (User $user): int => (int) $user->getId(), array_values($this->users));
    $group = $this->group->getId();
    $this->connection->executeStatement('DELETE FROM audit_log WHERE actor_id IN (?) OR organization_id = ?', [$users, $this->organization->getId()], [ArrayParameterType::INTEGER]);
    $this->connection->executeStatement('DELETE FROM capture_schedule WHERE owner_id IN (?)', [$users], [ArrayParameterType::INTEGER]);
    $this->connection->delete('scenario', ['source_group_id' => $group]);
    $this->connection->executeStatement('UPDATE snapshot SET payload_snapshot_id = NULL WHERE source_id IN (SELECT id FROM source WHERE source_group_id = ?)', [$group]);
    $this->connection->executeStatement('DELETE FROM snapshot WHERE source_id IN (SELECT id FROM source WHERE source_group_id = ?)', [$group]);
    $this->connection->delete('source', ['source_group_id' => $group]);
    $this->connection->delete('source_group', ['id' => $group]);
    $this->connection->delete('team', ['organization_id' => $this->organization->getId()]);
    $this->connection->delete('organization', ['id' => $this->organization->getId()]);
    $this->connection->executeStatement('DELETE FROM api_token WHERE user_id IN (?)', [$users], [ArrayParameterType::INTEGER]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?)', [$users], [ArrayParameterType::INTEGER]);
    $this->kernel->shutdown();
  }

  public function theVisibilityIsInheritedAndOnlyRestricted(FunctionalTester $I): void
  {
    $everyone = self::USERS;
    $this->assertSeen($everyone, $everyone, $everyone, 'Inherited from the organization.');

    // A source for a group: its captures and the scenario using it follow; the collection stays.
    $this->source->restrictVisibility(Scope::TEAM, $this->team);
    $team = ['boss', 'author', 'inside', 'reader'];
    $this->assertSeen($team, $team, $team, 'The group, the owners.');

    // A capture narrows its source; it never opens it.
    $this->first->restrictVisibility(Scope::PRIVATE);
    $this->first->setOwner($this->users['inside']);
    $this->assertSeen($team, ['inside'], $team, 'The capture of a member.');
    $this->first->setOwner($this->users['outside']);
    $this->assertSeen($team, [], $team, 'Its owner does not see the source.');

    $this->first->setOwner(null)->restrictVisibility(Scope::INHERIT);
    $this->source->restrictVisibility(Scope::PRIVATE);
    $this->assertSeen(['author'], ['author'], ['author'], 'Without an owner, the collection\'s, not the organization\'s.');

    $this->source->restrictVisibility(Scope::INHERIT);
    $this->scenario->restrictVisibility(Scope::PRIVATE);
    $this->assertSeen($everyone, $everyone, ['author'], 'The scenario alone.');

    // The group of a source does not outlive the collection's privacy.
    $this->scenario->restrictVisibility(Scope::INHERIT);
    $this->source->restrictVisibility(Scope::TEAM, $this->team);
    $this->group->shareWith(null);
    $this->assertSeen(['author'], ['author'], ['author'], 'The collection is private.');
  }

  public function theEditRightIsInheritedAndOnlyRestricted(FunctionalTester $I): void
  {
    $path = '/api/v1/sources/'.$this->source->getUuid();
    $rename = fn (): array => array_combine(self::USERS, array_map(fn (string $user): int => $this->call('PATCH', $path, $user, ['label' => 'permissions renamed'])[0], self::USERS));
    Assert::assertSame(['boss' => 200, 'author' => 200, 'inside' => 200, 'outside' => 200, 'reader' => 403], $rename());

    $this->group->restrictEditing(Scope::TEAM, $this->team);
    $this->manager->flush();
    Assert::assertSame(['boss' => 200, 'author' => 200, 'inside' => 200, 'outside' => 403, 'reader' => 403], $rename(), 'The collection\'s group, whose viewers still only read.');
    [$status, $data] = $this->call('POST', $path.'/capture', 'outside');
    Assert::assertSame([403, 'read_only'], [$status, $data['error']['code']]);
    Assert::assertStringContainsString('permissions renamed', $data['error']['message']);
    Assert::assertSame(200, $this->call('GET', $path, 'outside')[0], 'Still seen.');
    [, $data] = $this->call('GET', $path, 'outside');
    Assert::assertSame(['scope' => 'team', 'name' => $this->team->getName(), 'inherited' => true, 'names' => [$this->team->getName()]], $data['data']['permissions']['editing'] ?? $data['permissions']['editing'] ?? array_keys($data));

    $this->group->restrictEditing(Scope::INHERIT);
    $this->source->restrictEditing(Scope::PRIVATE);
    $this->manager->flush();
    Assert::assertSame(['boss' => 403, 'author' => 200, 'inside' => 403, 'outside' => 403, 'reader' => 403], $rename());

    // The admin: no button; the form is refused at save. Its captures follow it, the collection does not.
    $browser = $this->login('inside');
    $page = $browser->request('GET', self::BASE_URL.'/admin/source/'.$this->source->getUuid());
    Assert::assertCount(0, $page->filter('a[href*="/source/'.$this->source->getUuid().'/edit"]'));
    Assert::assertCount(0, $page->filter('a[href*="/admin/permissions/"]'));
    $form = $browser->request('GET', self::BASE_URL.'/admin/source/'.$this->source->getUuid().'/edit')->filter('form[name="Source"]')->form();
    $form['Source[label]'] = 'permissions refused';
    Assert::assertStringContainsString('mais pas le modifier', $browser->submit($form)->text());
    Assert::assertSame('permissions renamed', $this->connection->fetchOne('SELECT label FROM source WHERE id = ?', [$this->source->getId()]));
    $page = $browser->request('GET', self::BASE_URL.'/admin/source-group/'.$this->group->getUuid());
    Assert::assertSame(200, $browser->getResponse()->getStatusCode());
    Assert::assertGreaterThan(0, $page->filter('a[href*="/source-group/'.$this->group->getUuid().'/edit"]')->count());
  }

  public function thePageOffersAndSavesTheChoices(FunctionalTester $I): void
  {
    $author = $this->login('author');
    $url = self::BASE_URL.'/admin/permissions/source/'.$this->source->getUuid();
    $page = $author->request('GET', $url);
    // A mere member of the organization names none of its groups, not even theirs.
    $this->team->addMember($this->users['author']);
    $this->manager->flush();
    $page = $author->request('GET', $url);
    Assert::assertSame(['inherit', 'private'], $this->choices($page, 'visibility'));
    Assert::assertStringContainsString($this->organization->getName(), $page->filter('select[name="visibility[]"] option[value="inherit"]')->text());
    $boss = $this->login('boss');
    Assert::assertSame(['inherit', 'team:'.$this->team->getUuid()], $this->choices($boss->request('GET', $url), 'visibility'), 'Never private for someone else.');

    // A choice that is not offered is refused.
    $token = $page->filter('form[data-cs-permissions] input[name="_token"]')->attr('value');
    $author->request('POST', $url, ['_token' => $token, 'visibility' => ['team:'.$this->team->getUuid()], 'editing' => ['inherit']]);
    Assert::assertSame(422, $author->getResponse()->getStatusCode());
    // Nor may a member change what is not theirs.
    $member = $this->login('inside');
    $member->request('GET', $url);
    Assert::assertSame(404, $member->getResponse()->getStatusCode());

    // The boss keeps the edit right to the author's reach: allowed without holding it.
    $this->source->restrictEditing(Scope::PRIVATE);
    $this->manager->flush();
    $form = $boss->request('GET', $url)->filter('form[data-cs-permissions]')->form();
    $form['visibility'] = ['team:'.$this->team->getUuid()];
    $form['editing'] = ['inherit'];
    $page = $boss->submit($form);
    Assert::assertStringContainsString('enregistrés', $page->filter('#flash-messages .cs-toast.alert-success[role="status"]')->text());
    Assert::assertCount(1, $page->filter('[data-cs-visibility="team"]'));
    Assert::assertSame(['team', 'inherit'], array_values($this->connection->fetchAssociative('SELECT visibility, editing FROM source WHERE id = ?', [$this->source->getId()])));
    $entry = $this->connection->fetchAssociative('SELECT action, subject_type, changes FROM audit_log WHERE actor_id = ? ORDER BY id DESC LIMIT 1', [$this->users['boss']->getId()]);
    Assert::assertSame(['permissions.changed', 'source', '{"permissions":["visibility","editing"]}'], array_values($entry));
    $boss->request('GET', self::BASE_URL.'/admin/settings/audit');
    Assert::assertSame(200, $boss->getResponse()->getStatusCode());

    // The collection: its owner shares it, or keeps it.
    $collection = self::BASE_URL.'/admin/permissions/collection/'.$this->group->getUuid();
    $organization = 'organization:'.$this->organization->getUuid();
    Assert::assertSame(['private', $organization], $this->choices($author->request('GET', $collection), 'visibility'), 'The current sharing only.');
    $roles = new OrganizationRoles($this->connection);
    $roles->setRole($this->organization, $this->users['author'], OrganizationRoles::ADMIN);
    Assert::assertSame(['private', $organization, 'team:'.$this->team->getUuid()], $this->choices($author->request('GET', $collection), 'visibility'), 'An administrator, on their own collection.');
    $roles->setRole($this->organization, $this->users['author'], OrganizationRoles::EDITOR);
    Assert::assertNotContains('private', $this->choices($boss->request('GET', $collection), 'visibility'));
    $form = $author->request('GET', $collection)->filter('form[data-cs-permissions]')->form();
    $form['visibility'] = ['private'];
    $author->submit($form);
    Assert::assertNull($this->connection->fetchOne('SELECT organization_id FROM source_group WHERE id = ?', [$this->group->getId()]));
    $boss->request('GET', $collection);
    Assert::assertSame(404, $boss->getResponse()->getStatusCode());

    foreach (['source-group', 'source', 'snapshot', 'scenario'] as $list) {
      $page = $author->request('GET', self::BASE_URL.'/admin/'.$list);
      Assert::assertSame(200, $author->getResponse()->getStatusCode(), $list);
      Assert::assertGreaterThan(0, $page->filter('[data-cs-visibility="private"]')->count(), $list);
      Assert::assertGreaterThan(0, $page->filter('a[href*="/admin/permissions/"]')->count(), $list);
    }
    foreach (['capture' => $this->second, 'scenario' => $this->scenario] as $type => $element) {
      $author->request('GET', self::BASE_URL.'/admin/permissions/'.$type.'/'.$element->getUuid());
      Assert::assertSame(200, $author->getResponse()->getStatusCode(), $type);
    }
  }

  public function severalGroupsShareARight(FunctionalTester $I): void
  {
    $second = new Team($this->team->getName().'-second', $this->organization);
    $second->addMember($this->users['outside']);
    $third = new Team($this->team->getName().'-third', $this->organization);
    $this->manager->persist($second);
    $this->manager->persist($third);
    $this->manager->flush();
    [$a, $b, $c] = array_map(static fn (Team $team): string => 'team:'.$team->getUuid(), [$this->team, $second, $third]);

    $boss = $this->login('boss');
    $url = self::BASE_URL.'/admin/permissions/collection/'.$this->group->getUuid();
    $form = $boss->request('GET', $url)->filter('form[data-cs-permissions]')->form();
    $form['visibility'] = [$a, $b];
    $form['editing'] = [$b];
    $page = $boss->submit($form);
    Assert::assertStringContainsString($this->team->getName().', '.$second->getName(), $page->filter('[data-cs-visibility="team"]')->text());
    $this->reloadGroups();
    $everyone = self::USERS;
    $this->assertSeen($everyone, $everyone, $everyone, 'A member of any of the groups.');
    $path = '/api/v1/sources/'.$this->source->getUuid();
    Assert::assertSame([200, 403], [$this->call('PATCH', $path, 'outside', ['label' => 'permissions'])[0], $this->call('PATCH', $path, 'inside', ['label' => 'permissions'])[0]]);

    // One group for another: the scope is the same, the change is saved.
    $form = $boss->request('GET', $url)->filter('form[data-cs-permissions]')->form();
    Assert::assertSame([$a, $b], $form['visibility']->getValue());
    Assert::assertSame([$b], $form['editing']->getValue());
    $form['visibility'] = [$b, $c];
    $boss->submit($form);
    $this->reloadGroups();
    $left = ['boss', 'author', 'outside'];
    $this->assertSeen($left, $left, $left, 'Without the first group.');

    // A source of it narrows to groups of the collection only.
    Assert::assertSame(['inherit', $b, $c], $this->choices($boss->request('GET', self::BASE_URL.'/admin/permissions/source/'.$this->source->getUuid()), 'visibility'));

    // Both rights offer the same; whoever edits also sees.
    $page = $boss->request('GET', $url);
    Assert::assertSame($this->choices($page, 'visibility'), $this->choices($page, 'editing'));
    $token = $page->filter('form[data-cs-permissions] input[name="_token"]')->attr('value');
    foreach ([[[$b], [$a]], [[$b, $c], ['organization:'.$this->organization->getUuid()]]] as [$visibility, $editing]) {
      $page = $boss->request('POST', $url, ['_token' => $token, 'visibility' => $visibility, 'editing' => $editing]);
      Assert::assertSame(422, $boss->getResponse()->getStatusCode());
      Assert::assertStringContainsString('parmi la visibilité', $page->filter('.alert-danger')->text());
    }
    $stored = fn (): array => [
      $this->connection->fetchOne('SELECT editing FROM source_group WHERE id = ?', [$this->group->getId()]),
      $this->connection->fetchFirstColumn('SELECT team_id FROM source_group_editing_team WHERE source_group_id = ?', [$this->group->getId()]),
    ];
    Assert::assertSame(['team', [$second->getId()]], $stored());
    // The same choices: everyone who sees it edits, and goes on doing so when only the visibility changes.
    $boss->request('POST', $url, ['_token' => $token, 'visibility' => [$b, $c], 'editing' => [$c, $b]]);
    Assert::assertSame(['inherit', []], $stored());
    $boss->request('POST', $url, ['_token' => $token, 'visibility' => [$a], 'editing' => [$b, $c]]);
    Assert::assertSame(['inherit', []], $stored());

    foreach (['au moins une option' => [], 'même organisation' => ['organization:'.$this->organization->getUuid(), $a]] as $message => $visibility) {
      $page = $boss->request('POST', $url, ['_token' => $token, 'visibility' => $visibility, 'editing' => [$a]]);
      Assert::assertSame(422, $boss->getResponse()->getStatusCode());
      Assert::assertStringContainsString($message, $page->filter('.alert-danger')->text());
    }
  }

  public function aRestrictedCaptureLeavesTheOthersReadable(FunctionalTester $I): void
  {
    // The second one holds nothing of its own, and a schedule everyone sees points to the first.
    $schedule = (new CaptureSchedule())->setName('permissions')->setOwner($this->users['outside'])->setTargetType(CaptureSchedule::TARGET_SOURCE)
      ->setSource($this->source)->setComparisonMode(CaptureSchedule::COMPARE_REFERENCE)->setReferenceSnapshot($this->first)->setEnabled(false);
    $run = new CaptureScheduleRun($schedule, true, new \DateTimeImmutable());
    $run->finish(CaptureSchedule::STATUS_SUCCESS, null, new \DateTimeImmutable(), $this->first);
    $this->manager->persist($schedule);
    $this->manager->persist($run);
    $this->manager->flush();

    $author = $this->login('author');
    $form = $author->request('GET', self::BASE_URL.'/admin/permissions/capture/'.$this->first->getUuid())->filter('form[data-cs-permissions]')->form();
    $form['visibility'] = ['private'];
    $author->submit($form);
    Assert::assertSame(200, $author->getResponse()->getStatusCode());
    Assert::assertSame(
      [[$this->first->getId(), null], [$this->second->getId(), null], [$this->third->getId(), $this->second->getId()]],
      $this->connection->fetchAllNumeric('SELECT id, payload_snapshot_id FROM snapshot WHERE source_id = ? ORDER BY id', [$this->source->getId()]),
    );

    $outside = $this->login('outside');
    foreach (['first' => 404, 'second' => 200, 'third' => 200] as $name => $expected) {
      [$status, $data] = $this->call('GET', '/api/v1/captures/'.$this->$name->getUuid(), 'outside');
      Assert::assertSame($expected, $status, $name);
      if ($expected === 200) {
        Assert::assertStringContainsString('{\"id\":1}', json_encode($data, JSON_THROW_ON_ERROR));
        $outside->request('GET', self::BASE_URL.'/admin/snapshot/'.$this->$name->getUuid());
        Assert::assertSame(200, $outside->getResponse()->getStatusCode(), $name);
      }
    }
    foreach (['/admin/capture-schedule', '/admin/capture-schedule/'.$schedule->getUuid(), '/admin/capture-schedule/'.$schedule->getUuid().'/edit', '/admin'] as $path) {
      $page = $outside->request('GET', self::BASE_URL.$path);
      Assert::assertSame(200, $outside->getResponse()->getStatusCode(), $path);
      Assert::assertCount(0, $page->filter('a[href$="/admin/snapshot/'.$this->first->getUuid().'"]'), $path);
    }
    Assert::assertSame(200, $this->call('GET', '/api/v1/schedules/'.$schedule->getUuid(), 'outside')[0]);
    Assert::assertSame(200, $this->call('GET', '/api/v1/runs/'.$run->getUuid(), 'outside')[0]);
  }

  /**
   * Who sees the source, the first capture and the scenario: by the SQL filter, and by the PHP rule of the worker,
   * which only knows what restricts them.
   *
   * @param list<string> $source
   * @param list<string> $capture
   * @param list<string> $scenario
   */
  private function assertSeen(array $source, array $capture, array $scenario, string $message): void
  {
    $this->manager->flush();
    $permissions = new Permissions(new OrganizationRoles($this->connection));
    foreach ([[$this->source, $source], [$this->first, $capture], [$this->scenario, $scenario]] as [$element, $expected]) {
      $seen = array_values(array_filter(self::USERS, fn (string $name): bool => $this->isFound($element, $this->users[$name])));
      Assert::assertSame($expected, $seen, $message.' '.$element::class);
      if ($element instanceof Scenario) {
        // Its steps' sources too, as the filter does.
        continue;
      }
      Assert::assertSame($expected, array_values(array_filter(self::USERS, fn (string $name): bool => $permissions->allowsSeeing($this->users[$name], $element))), $message.' PHP '.$element::class);
    }
  }

  /** What another process saved: refresh() leaves a loaded collection as it is. */
  private function reloadGroups(): void
  {
    $this->manager->refresh($this->group);
    (new \ReflectionProperty(SourceGroup::class, 'teams'))->getValue($this->group)->setInitialized(false);
  }

  private function isFound(Restrictable $element, User $user): bool
  {
    $filters = $this->manager->getFilters();
    $filters->enable('capture_access')->setParameter('user_id', $user->getId(), Types::INTEGER);
    try {
      return $this->manager->getRepository($element::class)->findOneBy(['id' => $element->getId()]) !== null;
    } finally {
      $filters->disable('capture_access');
    }
  }

  /** @return list<string> */
  private function choices(Crawler $page, string $field): array
  {
    return $page->filter('select[name="'.$field.'[]"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));
  }

  /** @return array{int, mixed} */
  private function call(string $method, string $path, string $user, ?array $json = null): array
  {
    $options = ['headers' => ['Authorization' => 'Bearer '.$this->tokens[$user]]];
    if ($json !== null) {
      $options['json'] = $json;
    }
    $response = HttpClient::create()->request($method, self::BASE_URL.$path, $options);
    $content = $response->getContent(false);

    return [$response->getStatusCode(), $content === '' ? null : json_decode($content, true)];
  }

  private function login(string $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $this->users[$user]->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
