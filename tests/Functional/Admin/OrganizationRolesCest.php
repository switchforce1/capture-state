<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Organization;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Kernel;
use App\Organization\OrganizationRoles;
use App\Repository\ApiTokenRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * Roles in an organization (viewer, editor, admin) applied in the admin, the API and the MCP
 * server; two-factor authentication turned on by a user; the audit log read by admins.
 */
final class OrganizationRolesCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'cheqgaps-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $owner;
  private User $viewer;
  private User $editor;
  private User $admin;
  private Organization $organization;
  private SourceGroup $group;
  private Source $source;
  /** @var array<string, string> API tokens by user */
  private array $tokens = [];

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'roles-'.bin2hex(random_bytes(6));
    foreach (['owner', 'viewer', 'editor', 'admin'] as $name) {
      $this->$name = new User("$marker-$name@example.test");
      $this->$name->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $this->manager->persist($this->$name);
    }
    $this->organization = new Organization("$marker-org", $this->owner);
    foreach ([$this->viewer, $this->editor, $this->admin] as $member) {
      $this->organization->addMember($member);
    }
    $this->group = (new SourceGroup())->setName("$marker-collection");
    $this->group->setOwner($this->owner);
    $this->group->assignToOrganization($this->organization);
    $this->source = (new Source())->setLabel("$marker-products")->setUrl('https://example.test/products');
    $this->group->addSource($this->source);
    foreach ([$this->organization, $this->group, $this->source] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
    $roles = new OrganizationRoles($this->connection);
    $roles->setRole($this->organization, $this->viewer, OrganizationRoles::VIEWER);
    $roles->setRole($this->organization, $this->admin, OrganizationRoles::ADMIN);
    $tokens = new ApiTokenRepository($this->connection);
    foreach (['viewer', 'editor'] as $name) {
      $this->tokens[$name] = $tokens->create((int) $this->$name->getId(), 'ci', 30)['token'];
    }
  }

  public function _after(): void
  {
    $users = array_map(fn (string $name): int => (int) $this->$name->getId(), ['owner', 'viewer', 'editor', 'admin']);
    $this->connection->executeStatement('DELETE FROM audit_log WHERE actor_id IN (?) OR organization_id = ?', [$users, $this->organization->getId()], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
    $this->connection->executeStatement('DELETE FROM snapshot WHERE source_id = ?', [$this->source->getId()]);
    $this->connection->delete('source', ['source_group_id' => $this->group->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->delete('organization', ['id' => $this->organization->getId()]);
    $this->connection->executeStatement('DELETE FROM api_token WHERE user_id IN (?)', [$users], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?)', [$users], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
    $this->kernel->shutdown();
  }

  public function aViewerReadsButChangesNothing(FunctionalTester $I): void
  {
    $roles = new OrganizationRoles($this->connection);
    Assert::assertSame([OrganizationRoles::OWNER, OrganizationRoles::VIEWER, OrganizationRoles::EDITOR, OrganizationRoles::ADMIN], array_map(fn (User $user): ?string => $roles->forCollection($user, $this->group), [$this->owner, $this->viewer, $this->editor, $this->admin]));

    // The API and MCP: reads, no change nor capture.
    $source = '/api/v1/sources/'.$this->source->getUuid();
    Assert::assertSame(200, $this->call('GET', $source, 'viewer')[0]);
    foreach ([['PATCH', $source, ['label' => 'x']], ['POST', $source.'/capture', null], ['POST', '/api/v1/sources', ['collection_id' => $this->group->getUuid(), 'label' => 'x', 'url' => 'https://example.test/x']]] as [$method, $path, $body]) {
      [$status, $data] = $this->call($method, $path, 'viewer', $body);
      Assert::assertSame([403, 'read_only'], [$status, $data['error']['code'] ?? null], "$method $path");
      Assert::assertStringContainsString($this->group->getName(), $data['error']['message']);
    }
    [, $data] = $this->call('POST', '/mcp', 'viewer', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'update_source', 'arguments' => ['source_id' => $this->source->getUuid(), 'label' => 'x']]]);
    Assert::assertSame([true, 'read_only'], [$data['result']['isError'], $data['result']['structuredContent']['error']['code']]);
    Assert::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM snapshot WHERE source_id = ?', [$this->source->getId()]), 'Nothing captured.');

    // The admin: no edit button, and the edit form refused at save, back with the reason.
    $browser = $this->login($this->viewer);
    $list = $browser->request('GET', self::BASE_URL.'/admin/source?filters[sourceGroup][comparison]=%3D&filters[sourceGroup][value]='.$this->group->getUuid());
    Assert::assertStringContainsString($this->source->getLabel(), $list->text());
    Assert::assertCount(0, $list->filter('a[href*="/admin/source/'.$this->source->getUuid().'/edit"]'));
    $detail = $browser->request('GET', self::BASE_URL.'/admin/source/'.$this->source->getUuid());
    Assert::assertStringContainsString($this->source->getLabel(), $detail->filter('.cs-detail')->text());
    Assert::assertCount(0, $detail->filter('[data-cs-source-test]'));
    $form = $browser->request('GET', self::BASE_URL.'/admin/source/'.$this->source->getUuid().'/edit')->filter('form[name="Source"]')->form();
    $form['Source[label]'] = 'Renamed by a viewer';
    $page = $browser->submit($form);
    Assert::assertStringContainsString('lecture seule', $page->text());
    $this->manager->clear();
    Assert::assertSame($this->source->getLabel(), $this->manager->find(Source::class, $this->source->getId())->getLabel());

    // An editor changes it, through the API too; the audit log records who, what and how.
    [$status] = $this->call('PATCH', $source, 'editor', ['label' => 'Produits v2', 'headers' => ['Authorization' => 'Bearer secret-value']]);
    Assert::assertSame(200, $status);
    $entry = $this->connection->fetchAssociative('SELECT * FROM audit_log WHERE actor_id = ? ORDER BY id DESC LIMIT 1', [$this->editor->getId()]);
    Assert::assertSame(['source.updated', 'api', $this->organization->getId(), 'Produits v2'], [$entry['action'], $entry['via'], (int) $entry['organization_id'], $entry['subject_label']]);
    Assert::assertSame(['fields' => ['label', 'headers']], json_decode($entry['changes'], true));
    Assert::assertStringNotContainsString('secret-value', $entry['changes']);
  }

  public function anAdminManagesRolesAndReadsTheAuditLog(FunctionalTester $I): void
  {
    $browser = $this->login($this->admin);
    $page = $browser->request('GET', self::BASE_URL.'/admin/organization/'.$this->organization->getUuid());
    Assert::assertCount(1, $page->filter('[data-cs-role="viewer"]'));
    // The admin promotes the viewer: their changes then go through.
    $form = $page->filter('input[name="email"][value="'.$this->viewer->getUserIdentifier().'"]')->closest('form')->filter('button[value="role"]')->form();
    $form['role'] = OrganizationRoles::EDITOR;
    $browser->submit($form);
    Assert::assertSame(OrganizationRoles::EDITOR, (new OrganizationRoles($this->connection))->forCollection($this->viewer, $this->group));
    Assert::assertSame(200, $this->call('PATCH', '/api/v1/sources/'.$this->source->getUuid(), 'viewer', ['label' => 'Promoted'])[0]);
    // The network exceptions stay the owner's.
    Assert::assertCount(0, $browser->request('GET', self::BASE_URL.'/admin/organization/'.$this->organization->getUuid())->filter('textarea[name="entries"]'));

    $audit = $browser->request('GET', self::BASE_URL.'/admin/settings/audit');
    $actions = $audit->filter('[data-cs-audit-action]')->each(static fn ($row): string => $row->attr('data-cs-audit-action'));
    Assert::assertContains('member.role_changed', $actions);
    Assert::assertContains('source.updated', $actions);
    // The filter form sends "All organizations" as an empty value; a broken page number is the first page.
    $browser->submit($audit->filter('#cs-audit-organization')->closest('form')->form(['organization' => '']));
    Assert::assertSame(200, $browser->getResponse()->getStatusCode());
    Assert::assertStringContainsString('organization=', $browser->getRequest()->getUri());
    $browser->request('GET', self::BASE_URL.'/admin/settings/audit?organization='.$this->organization->getUuid().'&page=x');
    Assert::assertSame(200, $browser->getResponse()->getStatusCode());

    // An editor is not an admin: only their own entries, and no member management.
    $editor = $this->login($this->editor);
    Assert::assertCount(0, $editor->request('GET', self::BASE_URL.'/admin/settings/audit')->filter('[data-cs-audit-action="member.role_changed"]'));
    Assert::assertCount(0, $editor->request('GET', self::BASE_URL.'/admin/organization/'.$this->organization->getUuid())->filter('select[name="role"]'));
  }

  public function twoFactorAuthenticationIsTurnedOnByTheUser(FunctionalTester $I): void
  {
    $browser = $this->login($this->editor);
    $page = $browser->request('GET', self::BASE_URL.'/admin/security/two-factor');
    $page = $browser->submit($page->filter('form[action$="/two-factor/start"]')->form());
    $secret = str_replace(' ', '', $page->filter('[data-cs-totp-secret]')->text());
    Assert::assertMatchesRegularExpression('/^[A-Z2-7]{16,}$/', $secret);
    Assert::assertStringStartsWith('data:image/svg+xml;base64,', $page->filter('.cs-two-factor-qr')->attr('src'));
    // A wrong code keeps it off.
    $page = $browser->submit($page->filter('form[action$="/two-factor/confirm"]')->form(), ['code' => '000000']);
    Assert::assertStringContainsString('Code invalide', $page->text());
    $page = $browser->submit($page->filter('form[action$="/two-factor/confirm"]')->form(), ['code' => TOTP::createFromSecret($secret)->now()]);
    $codes = $page->filter('[data-cs-backup-codes] li')->each(static fn ($item): string => $item->text());
    Assert::assertCount(10, $codes);
    Assert::assertStringNotContainsString($secret, (string) $this->connection->fetchOne('SELECT totp_secret FROM app_user WHERE id = ?', [$this->editor->getId()]), 'Sealed.');
    Assert::assertSame('two_factor.enabled', $this->connection->fetchOne('SELECT action FROM audit_log WHERE actor_id = ? ORDER BY id DESC LIMIT 1', [$this->editor->getId()]));

    // The next sign-in asks for a code; a backup code works once.
    $next = $this->login($this->editor);
    Assert::assertStringContainsString('/2fa', $next->getHistory()->current()->getUri());
    $page = $next->submitForm('Vérifier', ['_auth_code' => '123456']);
    Assert::assertStringContainsString('n’est pas valide', $page->text());
    $next->submitForm('Vérifier', ['_auth_code' => $codes[0]]);
    Assert::assertStringContainsString('/admin', $next->getHistory()->current()->getUri());
    Assert::assertStringNotContainsString('/2fa', $next->getHistory()->current()->getUri());
    $again = $this->login($this->editor);
    Assert::assertStringContainsString('n’est pas valide', $again->submitForm('Vérifier', ['_auth_code' => $codes[0]])->text());
    // The API keeps using tokens.
    Assert::assertSame(200, $this->call('GET', '/api/v1/me', 'editor')[0]);

    // Off, with a code from the app.
    $page = $next->request('GET', self::BASE_URL.'/admin/security/two-factor');
    $next->submit($page->filter('form[action$="/two-factor/disable"]')->form(), ['code' => TOTP::createFromSecret($secret)->now()]);
    Assert::assertNull($this->connection->fetchOne('SELECT totp_secret FROM app_user WHERE id = ?', [$this->editor->getId()]));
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

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
