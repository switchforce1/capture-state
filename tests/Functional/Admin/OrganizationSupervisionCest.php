<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Builder\OrganizationOverviewBuilder;
use App\Entity\Organization;
use App\Entity\SourceGroup;
use App\Entity\Team;
use App\Entity\User;
use App\Kernel;
use App\Organization\OrganizationRoles;
use Doctrine\DBAL\ArrayParameterType;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/** An application administrator manages every organization, its groups and members, without changing its collections. */
final class OrganizationSupervisionCest
{
  private const string PASSWORD = 'cheqgaps-test-password';

  public function anApplicationAdministratorManagesEveryOrganization(FunctionalTester $I): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $kernel = new Kernel($_SERVER['APP_ENV'], false);
    $kernel->boot();
    $manager = $kernel->getContainer()->get('doctrine')->getManager();
    $connection = $manager->getConnection();
    $marker = 'supervision-'.bin2hex(random_bytes(6));
    $users = [];
    foreach (['owner', 'member', 'direct', 'stranger', 'administrator'] as $name) {
      $users[$name] = new User("$marker-$name@example.test");
      $users[$name]->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $manager->persist($users[$name]);
    }
    $users['administrator']->setAdministrator(true);
    $organization = new Organization("$marker-org", $users['owner']);
    $organization->addMember($users['direct']);
    $team = new Team("$marker-group", $organization);
    $team->addMember($users['member']);
    $group = (new SourceGroup())->setName("$marker-collection");
    $group->setOwner($users['owner']);
    $group->assignToTeam($team);
    foreach ([$organization, $team, $group] as $entity) {
      $manager->persist($entity);
    }
    $manager->flush();

    $list = 'http://nginx/admin/organization?query='.$marker;
    $detail = 'http://nginx/admin/organization/'.$organization->getUuid();
    $teamPage = 'http://nginx/admin/organizations/teams/'.$team->getUuid();
    try {
      $browser = $this->login($users['administrator']);
      $rows = $browser->request('GET', $list)->filter('table.datagrid tbody tr[data-id]');
      Assert::assertCount(1, $rows);
      Assert::assertStringContainsString('Aucun', $rows->text());
      foreach (['owner', 'member'] as $role) {
        $filtered = $browser->request('GET', $list.'&'.http_build_query(['filters' => ['role' => ['comparison' => '=', 'value' => $role]]]));
        Assert::assertSame(200, $browser->getResponse()->getStatusCode());
        Assert::assertCount(0, $filtered->filter('table.datagrid tbody tr[data-id]'), $role);
      }

      $page = $browser->request('GET', $detail);
      Assert::assertSame(200, $browser->getResponse()->getStatusCode());
      Assert::assertCount(1, $page->filter('[data-cs-supervisor]'));
      Assert::assertStringContainsString("$marker-group", $page->filter('.cs-org')->text());
      Assert::assertStringContainsString("$marker-direct@", $page->filter('.cs-org')->text());
      Assert::assertStringContainsString("$marker-collection", $page->text());

      $page = $browser->request('GET', $teamPage);
      Assert::assertSame(200, $browser->getResponse()->getStatusCode());
      Assert::assertStringContainsString("$marker-member@", $page->filter('[data-cs-list="members"]')->text());
      Assert::assertStringContainsString("$marker-collection", $page->text());

      // A member of the group changes role, then leaves.
      $role = fn (Team|Organization $target, string $name): string|false => $connection->fetchOne(
        $target instanceof Team ? 'SELECT role FROM team_member WHERE team_id = ? AND user_id = ?' : 'SELECT role FROM organization_member WHERE organization_id = ? AND user_id = ?',
        [$target->getId(), $users[$name]->getId()],
      );
      $browser->submit($page->filter('[data-cs-list="members"] button[value="role"]')->form(), ['role' => 'viewer']);
      Assert::assertSame('viewer', $role($team, 'member'));
      $browser->submit($browser->request('GET', $teamPage)->filter('[data-cs-list="members"] button[value="remove"]')->form());
      Assert::assertFalse($role($team, 'member'));
      $browser->submit($browser->request('GET', $teamPage)->filter('.cs-team-add button[value="add"]')->form(), ['email' => $users['member']->getUserIdentifier()]);
      Assert::assertSame('editor', $role($team, 'member'));

      // A new group, a new name, and the administrator joins and leaves.
      $browser->submit($browser->request('GET', $detail)->filter('form[action$="/teams"]')->form(), ['name' => "$marker-new"]);
      Assert::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM team WHERE organization_id = ? AND name = ?', [$organization->getId(), "$marker-new"]));
      $add = 'form[action$="/membership"] button[value="add"]';
      $browser->submit($browser->request('GET', $detail)->filter($add)->form(), ['email' => $users['administrator']->getUserIdentifier()]);
      Assert::assertSame('editor', $role($organization, 'administrator'));
      $connection->delete('organization_member', ['organization_id' => $organization->getId(), 'user_id' => $users['administrator']->getId()]);
      $edit = $browser->request('GET', $detail.'/edit');
      Assert::assertSame(200, $browser->getResponse()->getStatusCode());
      $browser->submit($edit->filter('form#edit-Organization-form')->form(), ['Organization[name]' => "$marker-renamed"]);
      Assert::assertSame("$marker-renamed", $connection->fetchOne('SELECT name FROM organization WHERE id = ?', [$organization->getId()]));

      // All of it is in the audit log, which they read.
      $audit = $browser->request('GET', 'http://nginx/admin/settings/audit?organization='.$organization->getUuid());
      Assert::assertSame(2, $audit->filter('[data-cs-audit-action="organization.updated"]')->count());
      Assert::assertSame(1, $audit->filter('[data-cs-audit-action="member.role_changed"]')->count());

      // The network form needs the operator's ranges: only who gets it is checked.
      $overview = (new OrganizationOverviewBuilder($manager, new OrganizationRoles($connection)))->build($organization, $users['administrator']);
      Assert::assertTrue($overview['can_set_network']);
      Assert::assertFalse((new OrganizationOverviewBuilder($manager, new OrganizationRoles($connection)))->build($organization, $users['stranger'])['can_set_network']);

      // Anyone else still sees only their own.
      $stranger = $this->login($users['stranger']);
      Assert::assertCount(0, $stranger->request('GET', $list)->filter('table.datagrid tbody tr[data-id]'));
      foreach ([$detail, $detail.'/edit', $teamPage] as $url) {
        $stranger->request('GET', $url);
        Assert::assertSame(404, $stranger->getResponse()->getStatusCode());
      }
      $member = $this->login($users['member']);
      $page = $member->request('GET', $list.'&'.http_build_query(['filters' => ['role' => ['comparison' => '=', 'value' => 'member']]]));
      Assert::assertSame(200, $member->getResponse()->getStatusCode());
      Assert::assertCount(1, $page->filter('table.datagrid tbody tr[data-id]'));
    } finally {
      $connection->delete('source_group', ['id' => $group->getId()]);
      $connection->delete('audit_log', ['organization_id' => $organization->getId()]);
      $connection->delete('team', ['organization_id' => $organization->getId()]);
      $connection->delete('organization', ['id' => $organization->getId()]);
      $connection->executeStatement('DELETE FROM app_user WHERE id IN (?)', [array_map(static fn (User $user): int => (int) $user->getId(), array_values($users))], [ArrayParameterType::INTEGER]);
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
