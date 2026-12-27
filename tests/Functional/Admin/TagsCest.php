<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Organization;
use App\Entity\SourceGroup;
use App\Entity\Tag;
use App\Entity\Team;
use App\Entity\User;
use App\Kernel;
use App\Organization\OrganizationRoles;
use App\Repository\OrganizationRepository;
use App\Repository\TagRepository;
use App\Tag\TagAccess;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Translation\IdentityTranslator;
use Tests\Support\FunctionalTester;

/** Whom a tag is for, and who changes it, by who created it. */
final class TagsCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'capture-state-test-password';
  private const USERS = ['owner', 'manager', 'member', 'colleague', 'viewer', 'outsider', 'administrator'];

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private TagAccess $access;
  private string $marker;
  /** @var array<string, User> */
  private array $users = [];
  private Organization $organization;
  private Team $team;
  private SourceGroup $group;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $this->marker = 'tags-'.bin2hex(random_bytes(6));
    foreach (self::USERS as $name) {
      $user = new User("$this->marker-$name@example.test");
      $user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $user->setAdministrator($name === 'administrator');
      $this->manager->persist($this->users[$name] = $user);
    }
    $this->organization = new Organization("$this->marker-org", $this->users['owner']);
    foreach (['manager', 'member', 'colleague', 'viewer'] as $name) {
      $this->organization->addMember($this->users[$name]);
    }
    $this->team = new Team("$this->marker-team", $this->organization);
    $this->organization->getTeams()->add($this->team);
    $this->team->addMember($this->users['member']);
    $this->group = (new SourceGroup())->setName("$this->marker-collection");
    $this->group->setOwner($this->users['colleague']);
    foreach ([$this->organization, $this->team, $this->group] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
    $roles = new OrganizationRoles($this->connection);
    $roles->setRole($this->organization, $this->users['manager'], OrganizationRoles::ADMIN);
    $roles->setRole($this->organization, $this->users['viewer'], OrganizationRoles::VIEWER);
    $organizations = $this->manager->getRepository(Organization::class);
    \assert($organizations instanceof OrganizationRepository);
    $this->access = new TagAccess($roles, $organizations, new IdentityTranslator());
  }

  public function _after(): void
  {
    $ids = array_map(static fn (User $user): int => (int) $user->getId(), array_values($this->users));
    $in = [ArrayParameterType::INTEGER];
    $this->connection->executeStatement('DELETE FROM audit_log WHERE actor_id IN (?)', [$ids], $in);
    $this->connection->delete('source', ['source_group_id' => $this->group->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM tag WHERE owner_id IN (?)', [$ids], $in);
    $this->connection->delete('team', ['id' => $this->team->getId()]);
    $this->connection->delete('organization', ['id' => $this->organization->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?)', [$ids], $in);
    $this->kernel->shutdown();
  }

  public function itsCreatorDecidesWhoUsesAndChangesIt(FunctionalTester $I): void
  {
    $whole = 'organization:'.$this->organization->getId();
    $team = 'team:'.$this->team->getId();
    $inOrganization = ['owner', 'manager', 'member', 'colleague', 'viewer'];
    // Creator, visibility => who uses it, who changes it, who deletes it.
    foreach ([
      ['administrator', 'everyone', self::USERS, ['administrator'], ['administrator']],
      ['administrator', $whole, [...$inOrganization, 'administrator'], ['administrator'], ['administrator']],
      ['owner', $whole, $inOrganization, ['owner', 'manager'], ['owner', 'manager']],
      ['manager', $whole, $inOrganization, ['owner', 'manager'], ['owner', 'manager']],
      ['member', $whole, $inOrganization, ['owner', 'manager', 'member', 'colleague'], ['owner', 'manager', 'member']],
      ['member', $team, ['owner', 'member'], ['owner', 'member'], ['owner', 'member']],
      ['outsider', 'private', ['outsider'], ['outsider'], ['outsider']],
    ] as [$creator, $sharing, $use, $edit, $delete]) {
      $tag = $this->tag($creator, $sharing);
      $case = "$creator $sharing";
      $who = fn (callable $may): array => array_values(array_filter(self::USERS, fn (string $name): bool => $may($this->users[$name])));
      Assert::assertSame($use, $who(fn (User $user): bool => $this->access->isSharedWith($tag, $user)), "$case: used");
      Assert::assertSame($edit, $who(fn (User $user): bool => $this->access->canEdit($tag, $user)), "$case: changed");
      Assert::assertSame($delete, $who(fn (User $user): bool => $this->access->canDelete($tag, $user)), "$case: deleted");
      // The same rule in DQL, for the source form, and in SQL.
      Assert::assertSame($use, $who(fn (User $user): bool => $this->offered($tag, $user)), "$case: offered");
      Assert::assertSame($use, $who(fn (User $user): bool => $this->filtered($tag, $user)), "$case: filter");
    }

    // Not offered: a group one is not in, everyone, a viewer's organization, another's organization.
    foreach ([['colleague', $team], ['colleague', 'everyone'], ['colleague', 'private'], ['viewer', $whole], ['outsider', $whole], ['administrator', $team]] as [$creator, $sharing]) {
      $I->expectThrowable(\InvalidArgumentException::class, fn () => $this->tag($creator, $sharing));
    }
    // An administrator since: the tags they had stay theirs alone.
    $former = $this->tag('outsider', 'private');
    $this->users['outsider']->setAdministrator(true);
    Assert::assertArrayNotHasKey('everyone', $this->access->choices($former, $this->users['outsider']));
    Assert::assertFalse($former->isForEveryone());
  }

  public function theFormAndTheListFollow(FunctionalTester $I): void
  {
    $member = $this->login($this->users['member']);
    $form = $member->request('GET', self::BASE_URL.'/admin/tag/new')->filter('form[name="Tag"]')->form();
    $options = array_values(array_filter($form['Tag[sharing]']->availableOptionValues()));
    sort($options);
    Assert::assertSame(['organization:'.$this->organization->getId(), 'team:'.$this->team->getId()], $options);
    $member->submit($form, ['Tag[label]' => "$this->marker-none"]);
    Assert::assertSame(422, $member->getResponse()->getStatusCode(), 'It must be chosen.');
    $member->submit($form, ['Tag[label]' => "$this->marker-shared", 'Tag[sharing]' => 'organization:'.$this->organization->getId()]);
    Assert::assertSame(200, $member->getResponse()->getStatusCode());
    $id = (int) $this->connection->fetchOne('SELECT id FROM tag WHERE label = ? AND origin = ? AND organization_id = ?', ["$this->marker-shared", Tag::BY_MEMBER, $this->organization->getId()]);
    Assert::assertGreaterThan(0, $id);

    // A colleague changes it, not whom it is for, and does not delete it.
    $colleague = $this->login($this->users['colleague']);
    $row = $colleague->request('GET', self::BASE_URL.'/admin/tag?query='.$this->marker)->filter('tbody')->first();
    Assert::assertStringContainsString('toute l’organisation', $row->text());
    Assert::assertStringContainsString($this->users['member']->getUserIdentifier(), $row->text());
    Assert::assertCount(1, $row->filter('a[href*="/admin/tag/'.$id.'/edit"]'));
    Assert::assertCount(0, $row->filter('[formaction*="/admin/tag/'.$id.'/delete"], [href*="/admin/tag/'.$id.'/delete"]'));
    $page = $colleague->request('GET', self::BASE_URL.'/admin/tag/'.$id.'/edit');
    Assert::assertNotNull($page->filter('select[name="Tag[sharing]"]')->attr('disabled'));
    $token = $page->filter('input[name="Tag[_token]"]')->attr('value');
    $colleague->request('POST', self::BASE_URL.'/admin/tag/'.$id.'/edit', ['Tag' => ['_token' => $token, 'label' => "$this->marker-renamed", 'sharing' => 'private'], 'ea' => ['newForm' => ['btn' => 'saveAndReturn']]]);
    Assert::assertSame(["$this->marker-renamed", $this->organization->getId()], array_values($this->connection->fetchAssociative('SELECT label, organization_id FROM tag WHERE id = ?', [$id])));

    $viewer = $this->login($this->users['viewer']);
    $viewer->request('GET', self::BASE_URL.'/admin/tag/'.$id.'/edit');
    Assert::assertSame(403, $viewer->getResponse()->getStatusCode());

    // An application administrator's: used by all, changed by none of them, its author unnamed.
    $everyone = $this->tag('administrator', 'everyone');
    $private = $this->tag('outsider', 'private');
    $list = $colleague->request('GET', self::BASE_URL.'/admin/tag?query='.$this->marker);
    Assert::assertStringContainsString('Tous les utilisateurs', $list->text());
    Assert::assertStringContainsString('Administrateur de l’application', $list->text());
    Assert::assertStringNotContainsString($this->users['administrator']->getUserIdentifier(), $list->html());
    $colleague->request('GET', self::BASE_URL.'/admin/tag/'.$everyone->getId().'/edit');
    Assert::assertSame(403, $colleague->getResponse()->getStatusCode());
    $source = $colleague->request('GET', self::BASE_URL.'/admin/source/new')->filter('form[name="Source"]')->form();
    $offered = $source['Source[tags]']->availableOptionValues();
    Assert::assertContains((string) $everyone->getId(), $offered);
    Assert::assertContains((string) $id, $offered);
    Assert::assertNotContains((string) $private->getId(), $offered);
  }

  private function tag(string $creator, string $sharing): Tag
  {
    $tag = (new Tag())->setLabel("$this->marker-$creator-$sharing");
    $tag->setOwner($this->users[$creator]);
    $this->access->share($tag, $this->users[$creator], $sharing);
    $this->manager->persist($tag);
    $this->manager->flush();

    return $tag;
  }

  private function offered(Tag $tag, User $user): bool
  {
    $tags = $this->manager->getRepository(Tag::class);
    \assert($tags instanceof TagRepository);

    return $tags->offeredTo($tags->createQueryBuilder('tag')->andWhere('tag = :tag')->setParameter('tag', $tag), $user)->getQuery()->getResult() !== [];
  }

  private function filtered(Tag $tag, User $user): bool
  {
    $filters = $this->manager->getFilters();
    $filters->enable('capture_access')->setParameter('user_id', $user->getId(), 'integer');
    try {
      return $this->manager->createQuery('SELECT COUNT(tag.id) FROM '.Tag::class.' tag WHERE tag = :tag')->setParameter('tag', $tag)->getSingleScalarResult() > 0;
    } finally {
      $filters->disable('capture_access');
    }
  }

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
