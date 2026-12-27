<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Organization;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
use App\Kernel;
use App\Organization\OrganizationRoles;
use Doctrine\DBAL\ArrayParameterType;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/** The collections and members of a group as two lists: filters, sorting, paging, and actions that come back to them. */
final class TeamListsCest
{
  private const string PASSWORD = 'capture-state-test-password';

  public function membersAreFilteredSortedAndPaged(FunctionalTester $I): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $kernel = new Kernel($_SERVER['APP_ENV'], false);
    $kernel->boot();
    $manager = $kernel->getContainer()->get('doctrine')->getManager();
    $connection = $manager->getConnection();
    $marker = 'team-'.bin2hex(random_bytes(6));
    $hash = password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
    $users = [];
    foreach (['owner', ...array_map(static fn (int $n): string => sprintf('m%02d', $n), range(1, 12))] as $name) {
      $users[$name] = new User("$marker-$name@example.test");
      $users[$name]->setPassword($hash);
      $manager->persist($users[$name]);
    }
    $organization = new Organization("$marker-org", $users['owner']);
    $team = new Team("$marker-group", $organization);
    foreach ($users as $name => $user) {
      if ($name !== 'owner') {
        $team->addMember($user);
      }
    }
    $manager->persist($organization);
    $manager->persist($team);
    foreach (['Alpha' => 0, 'Beta' => 2] as $name => $sources) {
      $group = (new SourceGroup())->setName("$marker $name");
      $group->setOwner($users['owner']);
      $group->assignToTeam($team);
      $manager->persist($group);
      for ($i = 0; $i < $sources; ++$i) {
        $source = (new Source())->setLabel("$marker-$i")->setUrl('https://example.test/');
        $group->addSource($source);
        $manager->persist($source);
      }
    }
    $manager->flush();
    $roles = new OrganizationRoles($connection);
    $roles->setRole($team, $users['m03'], OrganizationRoles::VIEWER);
    $roles->setRole($team, $users['m07'], OrganizationRoles::ADMIN);

    $path = '/admin/organizations/teams/'.$team->getId();
    $emails = static fn (Crawler $page): array => $page->filter('[data-cs-list="members"] tbody tr td:first-child')->each(
      static fn (Crawler $cell): string => preg_replace('/^.*-(m\d+)@.*$/', '$1', trim($cell->text())),
    );
    try {
      $owner = $this->login($users['owner']);
      $get = static fn (HttpBrowser $browser, array $query = []): Crawler => $browser->request('GET', 'http://nginx'.$path.($query === [] ? '' : '?'.http_build_query($query)));

      Assert::assertCount(12, $emails($get($owner)));
      // The filters are closed, except those of a list the URL filters.
      Assert::assertCount(0, $get($owner)->filter('[data-cs-filters][open]'));
      $filtered = $get($owner, ['members' => ['filters' => ['role' => ['value' => 'viewer']]]]);
      Assert::assertCount(1, $filtered->filter('[data-cs-list="members"] [data-cs-filters][open]'));
      Assert::assertCount(0, $filtered->filter('[data-cs-list="collections"] [data-cs-filters][open]'));
      Assert::assertSame(['m07'], $emails($get($owner, ['members' => ['filters' => ['email' => ['value' => 'M07@']]]])), 'Any case.');
      Assert::assertSame([], $emails($get($owner, ['members' => ['filters' => ['email' => ['value' => '%']]]])), 'Text, not a pattern.');
      Assert::assertSame(['m03'], $emails($get($owner, ['members' => ['filters' => ['role' => ['value' => 'viewer']]]])));
      Assert::assertSame('m12', $emails($get($owner, ['members' => ['sort' => ['email' => 'DESC']]]))[0]);
      $byRole = $emails($get($owner, ['members' => ['sort' => ['role' => 'ASC']]]));
      Assert::assertSame(['m03', 'm07'], [$byRole[0], $byRole[11]]);

      $second = $get($owner, ['members' => ['pageSize' => 10, 'page' => 2]]);
      Assert::assertSame(['m11', 'm12'], $emails($second));
      Assert::assertSame('12', $second->filter('[data-cs-list="members"] [data-cs-pager]')->attr('data-cs-count'));
      Assert::assertSame(['m11', 'm12'], $emails($get($owner, ['members' => ['pageSize' => 10, 'page' => 99]])), 'The last page.');
      // Whatever the URL holds, a list.
      Assert::assertCount(12, $emails($get($owner, ['members' => ['filters' => 'x', 'sort' => ['password' => 'ASC'], 'pageSize' => ['a'], 'page' => ['b']]])));

      // The collections have their own criteria, which leave the members alone, and the other way round.
      $names = static fn (Crawler $page): array => $page->filter('[data-cs-list="collections"] tbody tr')->each(
        static fn (Crawler $row): string => str_replace("$marker ", '', $row->filter('td')->eq(0)->text()).' '.$row->filter('td')->eq(1)->text(),
      );
      Assert::assertSame(['Alpha 0', 'Beta 2'], $names($get($owner)));
      Assert::assertSame(['Beta 2', 'Alpha 0'], $names($get($owner, ['collections' => ['sort' => ['sources' => 'DESC']]])));
      $both = $get($owner, ['collections' => ['filters' => ['name' => ['value' => 'BETA']]], 'members' => ['filters' => ['email' => ['value' => 'm07']]]]);
      Assert::assertSame([['Beta 2'], ['m07']], [$names($both), $emails($both)]);
      $sorted = $owner->click($both->filter('[data-cs-list="members"] th[data-column="email"] a')->link());
      Assert::assertSame([['Beta 2'], ['m07']], [$names($sorted), $emails($sorted)]);

      // An action comes back to the filtered list.
      $form = $get($owner, ['members' => ['filters' => ['role' => ['value' => 'viewer']]]])->filter('[data-cs-list="members"] button[value="role"]')->form();
      $page = $owner->submit($form, ['role' => 'admin']);
      Assert::assertStringContainsString('filters', $owner->getRequest()->getUri());
      Assert::assertSame([], $emails($page));
      Assert::assertSame('admin', $connection->fetchOne('SELECT role FROM team_member WHERE team_id = ? AND user_id = ?', [$team->getId(), $users['m03']->getId()]));

      // A member reads the list, without any form to change it.
      $page = $get($this->login($users['m01']));
      Assert::assertCount(12, $emails($page));
      Assert::assertCount(0, $page->filter('form[action*="/membership"]'));
    } finally {
      $ids = array_map(static fn (User $user): int => (int) $user->getId(), array_values($users));
      $connection->executeStatement('DELETE FROM audit_log WHERE actor_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
      $connection->executeStatement('DELETE FROM source WHERE source_group_id IN (SELECT source_group_id FROM source_group_team WHERE team_id = ?)', [$team->getId()]);
      $connection->executeStatement('DELETE FROM source_group WHERE id IN (SELECT source_group_id FROM source_group_team WHERE team_id = ?)', [$team->getId()]);
      $connection->delete('team', ['id' => $team->getId()]);
      $connection->delete('organization', ['id' => $organization->getId()]);
      $connection->executeStatement('DELETE FROM app_user WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
      $kernel->shutdown();
    }
  }

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', 'http://nginx/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
