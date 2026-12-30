<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Organization;
use App\Entity\Team;
use App\Entity\User;
use App\Kernel;
use App\Repository\OrganizationRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * Network exceptions of an organization: only its owner changes them, never
 * while the operator opened no range, and the webhooks of every participant
 * (owner, direct member, team member) get them.
 */
final class OrganizationNetworkExceptionsCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'cheqgaps-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  /** @var array<string, User> */
  private array $users = [];
  private Organization $organization;
  private Team $team;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'network-'.bin2hex(random_bytes(6));
    foreach (['owner', 'member', 'team', 'stranger'] as $role) {
      $this->users[$role] = new User("$marker-$role@example.test");
      $this->users[$role]->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $this->manager->persist($this->users[$role]);
    }
    $this->organization = new Organization("$marker-org", $this->users['owner']);
    $this->organization->addMember($this->users['member']);
    $this->organization->setNetworkExceptions(['10.20.0.7']);
    $this->team = new Team("$marker-team", $this->organization);
    $this->team->addMember($this->users['team']);
    $this->manager->persist($this->organization);
    $this->manager->persist($this->team);
    $this->manager->flush();
  }

  public function _after(): void
  {
    $this->connection->delete('team', ['id' => $this->team->getId()]);
    $this->connection->delete('organization', ['id' => $this->organization->getId()]);
    foreach ($this->users as $user) {
      $this->connection->delete('app_user', ['id' => $user->getId()]);
    }
    $this->kernel->shutdown();
  }

  public function participantsWebhooksGetTheExceptions(FunctionalTester $I): void
  {
    /** @var OrganizationRepository $repository */
    $repository = $this->manager->getRepository(Organization::class);

    foreach (['owner', 'member', 'team'] as $role) {
      Assert::assertSame(['10.20.0.7'], $repository->networkExceptionsOf((int) $this->users[$role]->getId()), $role);
    }
    Assert::assertSame([], $repository->networkExceptionsOf((int) $this->users['stranger']->getId()));
  }

  public function onlyTheOwnerChangesThem(FunctionalTester $I): void
  {
    $url = self::BASE_URL.'/admin/organizations/'.$this->organization->getUuid().'/network-exceptions';

    // A member sees the organization, not the form, and cannot post to it.
    $member = $this->login($this->users['member']);
    $page = $member->request('GET', self::BASE_URL.'/admin/organization/'.$this->organization->getUuid());
    Assert::assertSame(200, $member->getResponse()->getStatusCode());
    Assert::assertCount(0, $page->filter('form[action$="/network-exceptions"]'));
    $member->request('POST', $url, ['_token' => 'none', 'entries' => '10.0.0.0/8']);
    Assert::assertContains($member->getResponse()->getStatusCode(), [403, 404]);

    // Without CAPTURE_ORGANIZATION_RANGES (the default), the owner sees the saved entries as
    // inactive and gets no form; a forged post changes nothing.
    $owner = $this->login($this->users['owner']);
    $page = $owner->request('GET', self::BASE_URL.'/admin/organization/'.$this->organization->getUuid());
    Assert::assertStringContainsString('L’exploitant n’a ouvert aucune plage', $page->filter('.cs-org-network')->text());
    Assert::assertStringContainsString('10.20.0.7', $page->filter('.cs-org-network')->text());
    Assert::assertCount(0, $page->filter('form[action$="/network-exceptions"]'));
    $owner->request('POST', $url, ['_token' => 'forged', 'entries' => '10.0.0.0/8']);
    Assert::assertSame(403, $owner->getResponse()->getStatusCode());
    Assert::assertSame('["10.20.0.7"]', $this->connection->fetchOne('SELECT network_exceptions FROM organization WHERE id = ?', [$this->organization->getId()]));
  }

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
