<?php

declare(strict_types=1);

namespace Tests\Acceptance\Admin;

use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\Tag;
use App\Entity\User;
use App\Kernel;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\AcceptanceTester;

class DashboardCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'capture-state-test-password';

  public function dashboardRequiresLogin(AcceptanceTester $I): void
  {
    $I->amOnPage('/admin');
    $I->seeCurrentUrlEquals('/login');
    $I->see('Connexion à Capture State');
    $I->click('Créer un compte');
    $I->seeCurrentUrlEquals('/register');
    $I->click('Retour à la connexion');
    $I->click('Mot de passe oublié ?');
    $I->seeCurrentUrlEquals('/password-reset');
    $I->amOnPage('/css/account.css');
    $I->seeResponseCodeIs(200);
  }

  public function chosenLanguageIsRemembered(): void
  {
    $client = new HttpBrowser(HttpClient::create());
    Assert::assertSame('fr', $this->get($client, '/login')->filter('html')->attr('lang'));
    foreach (['en' => 'Sign in to Capture State', 'es' => 'Iniciar sesión en Capture State', 'pt' => 'Iniciar sessão no Capture State'] as $locale => $heading) {
      $this->get($client, '/login?_locale='.$locale);
      // The cookie keeps the choice on the following pages.
      $page = $this->get($client, '/login');
      Assert::assertSame($locale, $page->filter('html')->attr('lang'));
      Assert::assertStringContainsString($heading, $page->text());
    }
    $this->get($client, '/?_locale=fr');
    Assert::assertStringContainsString('Connexion à Capture State', $this->get($client, '/login')->text());
  }

  public function signedAccountLinksCanOnlyBeUsedOnce(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $kernel = new Kernel($_SERVER['APP_ENV'], true);
    $kernel->boot();
    $application = new Application($kernel);
    $command = new CommandTester($application->find('app:user:link'));
    $connection = $kernel->getContainer()->get('doctrine')->getConnection();
    $email = 'account-link-'.bin2hex(random_bytes(6)).'@example.test';
    $client = new HttpBrowser(HttpClient::create());

    try {
      $command->execute(['email' => $email, '--base-url' => self::BASE_URL]);
      $command->assertCommandIsSuccessful();
      $invite = trim($command->getDisplay());
      $client->request('GET', $invite);
      $client->submitForm('Activer mon compte', ['password' => self::PASSWORD, 'confirmation' => self::PASSWORD]);
      Assert::assertSame(self::BASE_URL.'/login', $client->getRequest()->getUri());
      $client->request('GET', $invite);
      Assert::assertSame(400, $client->getResponse()->getStatusCode());

      $command->execute(['email' => $email, '--base-url' => self::BASE_URL, '--reset' => true]);
      $command->assertCommandIsSuccessful();
      $reset = trim($command->getDisplay());
      $client->request('GET', $reset);
      $newPassword = self::PASSWORD.'-changed';
      $client->submitForm('Enregistrer mon mot de passe', ['password' => $newPassword, 'confirmation' => $newPassword]);
      Assert::assertSame(self::BASE_URL.'/login', $client->getRequest()->getUri());
      $client->request('GET', $reset);
      Assert::assertSame(400, $client->getResponse()->getStatusCode());
      $this->get($client, '/login');
      $client->submitForm('Se connecter', ['_username' => $email, '_password' => $newPassword]);
      Assert::assertSame(self::BASE_URL.'/admin', $client->getRequest()->getUri());
    } finally {
      $connection->delete('app_user', ['email' => $email]);
      $kernel->shutdown();
    }
  }

  public function teamMembershipControlsCaptures(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $kernel = new Kernel($_SERVER['APP_ENV'], false);
    $kernel->boot();
    $manager = $kernel->getContainer()->get('doctrine')->getManager();
    $connection = $manager->getConnection();
    $marker = 'capture-access-'.bin2hex(random_bytes(6));
    $accounts = [];
    foreach (['owner', 'member', 'outsider'] as $role) {
      $account = new User("$marker-$role@example.test");
      $account->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
      $manager->persist($account);
      $accounts[$role] = $account;
    }

    $group = (new SourceGroup())->setName("$marker-data");
    $group->setOwner($accounts['owner']);
    $source = (new Source())->setLabel($group->getName())->setUrl('https://example.test/data');
    $group->addSource($source);
    $tag = (new Tag())->setLabel($group->getName());
    $tag->setOwner($accounts['owner']);
    $tag->addSource($source);
    $groupSnapshot = (new SourceGroupSnapshot())->setName($group->getName());
    $group->addSourceGroupSnapshot($groupSnapshot);
    $snapshot = (new Snapshot())->setSource($source)->setRawData('{"private": true}');
    $groupSnapshot->addSnapshot($snapshot);
    $comparison = (new Comparison())->setReason($group->getName())->setSource($source)
      ->setSnapshot1($snapshot)->setSnapshot2($snapshot);
    $groupComparison = (new SourceGroupComparison())->setReason($group->getName())
      ->setSourceGroupSnapshot1($groupSnapshot)->setSourceGroupSnapshot2($groupSnapshot);
    foreach ([$group, $source, $tag, $groupSnapshot, $snapshot, $comparison, $groupComparison] as $entity) {
      $manager->persist($entity);
    }
    $manager->flush();

    try {
      $owner = $this->login($accounts['owner']);
      $member = $this->login($accounts['member']);
      $outsider = $this->login($accounts['outsider']);
      $this->get($member, '/admin/source-group/'.$group->getId(), 404);

      $dashboard = $this->get($owner, '/admin');
      Assert::assertSame(self::BASE_URL.'/admin/source', $dashboard->selectLink('Sources')->attr('href'));
      Assert::assertSame(self::BASE_URL.'/admin/comparison', $dashboard->selectLink('Comparaisons de sources')->attr('href'));
      Assert::assertCount(1, $dashboard->filter(sprintf('.cs-recent a[href$="/admin/snapshot/%d"]', $snapshot->getId())));
      Assert::assertCount(1, $dashboard->filter(sprintf('.cs-recent a[href$="/admin/comparison/%d"]', $comparison->getId())));

      foreach (['comparison', 'snapshot', 'source-group-snapshot', 'source-group-comparison', 'source-group', 'tag'] as $section) {
        $this->get($owner, "/admin/$section");
      }
      $sourceDetail = $this->get($owner, '/admin/source/'.$source->getId());
      foreach ([
        '/admin/source/'.$source->getId() => '/admin/source',
        '/admin/source/new' => '/admin/source',
        '/admin/source/'.$source->getId().'/edit' => '/admin/source',
        '/admin/snapshot/'.$snapshot->getId() => '/admin/snapshot',
        '/admin/source-group/'.$group->getId() => '/admin/source-group',
      ] as $path => $listPath) {
        $page = $this->get($owner, $path);
        $backLink = $page->filter('.content-header-title a.cs-back-link');
        Assert::assertCount(1, $backLink, $path);
        Assert::assertSame(self::BASE_URL.$listPath, $backLink->attr('href'), $path);
        Assert::assertCount(0, $page->filter('.page-actions .action-index'), $path);
      }
      Assert::assertStringContainsString('Captures de sources', $this->get($owner, '/admin/snapshot/'.$snapshot->getId())->filter('.cs-back-link')->text());
      $sourceComparisons = $owner->click($sourceDetail->selectLink('Voir les comparaisons')->link());
      Assert::assertCount(1, $sourceComparisons->filter(sprintf('tr[data-id="%d"]', $comparison->getId())));
      $sourceSnapshots = $owner->click($sourceDetail->selectLink('Voir les captures')->link());
      Assert::assertSame(200, $owner->getResponse()->getStatusCode());
      Assert::assertCount(1, $sourceSnapshots->filter(sprintf('tr[data-id="%d"]', $snapshot->getId())));
      $groupDetail = $this->get($owner, '/admin/source-group/'.$group->getId());
      Assert::assertCount(1, $groupDetail->filter(sprintf('.cs-chip a[href$="/admin/source/%d"]', $source->getId())));
      $groupSources = $owner->click($groupDetail->selectLink('Voir les sources')->link());
      Assert::assertCount(1, $groupSources->filter(sprintf('tr[data-id="%d"]', $source->getId())));
      $groupSnapshotDetail = $this->get($owner, '/admin/source-group-snapshot/'.$groupSnapshot->getId());
      $groupSnapshotSnapshots = $owner->click($groupSnapshotDetail->selectLink('Voir les captures')->link());
      Assert::assertCount(1, $groupSnapshotSnapshots->filter(sprintf('tr[data-id="%d"]', $snapshot->getId())));
      $newSource = $this->get($owner, '/admin/source/new');
      Assert::assertStringContainsString('Créer "Source"', $newSource->text());
      Assert::assertSame(['JSON_URL', 'HTML_URL', 'XML_URL'], $newSource->filter('select[name="Source[typeCode]"] option')->each(
        static fn (Crawler $option): string => $option->attr('value'),
      ));
      Assert::assertSame('JSON_URL', $newSource->filter('select[name="Source[typeCode]"] option[selected]')->attr('value'));
      $sourceRow = $this->get($owner, '/admin/source')->filter(sprintf('tr[data-id="%d"]', $source->getId()));
      Assert::assertStringContainsString('JSON', $sourceRow->text());
      Assert::assertStringNotContainsString('JSON_URL', $sourceRow->text());
      Assert::assertStringContainsString('Guide d’utilisation', $this->get($owner, '/admin/documentation/guide')->text());

      $this->get($owner, '/admin/organizations');
      Assert::assertSame(self::BASE_URL.'/admin/organization', $owner->getRequest()->getUri());
      $this->get($owner, '/admin/organization/new');
      $owner->submitForm('Créer', ['Organization[name]' => $marker]);
      $organizationPath = (string) parse_url($owner->getRequest()->getUri(), PHP_URL_PATH);
      Assert::assertMatchesRegularExpression('#^/admin/organization/\d+$#', $organizationPath);
      $owner->submitForm('Créer un groupe', ['name' => 'Équipe de capture']);
      $owner->submitForm('Ajouter le membre', ['email' => $accounts['member']->getUserIdentifier()]);
      $owner->submitForm('Rattacher au groupe', ['source_group' => (string) $group->getId()]);
      Assert::assertCount(1, $owner->getCrawler()->filter('article.cs-team'));

      $roleFilter = static fn (string $role): string => '/admin/organization?'.http_build_query([
        'filters' => ['role' => ['comparison' => '=', 'value' => $role]],
      ]);
      $ownerRow = $this->get($owner, '/admin/organization')->filter('tbody tr')->reduce(
        static fn (Crawler $row): bool => str_contains($row->text(), $marker),
      );
      Assert::assertCount(1, $ownerRow);
      Assert::assertStringContainsString('Propriétaire', $ownerRow->text());
      Assert::assertStringContainsString($marker, $this->get($member, $roleFilter('member'))->filter('tbody')->text());
      Assert::assertStringNotContainsString($marker, $this->get($member, $roleFilter('owner'))->filter('tbody')->text());
      Assert::assertStringNotContainsString($marker, $this->get($outsider, '/admin/organization')->filter('tbody')->text());
      $memberView = $this->get($member, $organizationPath);
      Assert::assertStringContainsString('Équipe de capture', $memberView->text());
      Assert::assertCount(0, $memberView->filter('form[action*="/admin/organizations/"]'));
      $this->get($member, $organizationPath.'/edit', 404);
      $this->get($outsider, $organizationPath, 404);

      foreach ([
        'source-group' => $group->getId(),
        'source' => $source->getId(),
        'snapshot' => $snapshot->getId(),
        'comparison' => $comparison->getId(),
        'source-group-snapshot' => $groupSnapshot->getId(),
        'source-group-comparison' => $groupComparison->getId(),
        'tag' => $tag->getId(),
      ] as $section => $id) {
        $detail = $this->get($member, "/admin/$section/$id");
        Assert::assertCount(1, $detail->filter('.cs-detail .cs-org-header'), $section);
        Assert::assertGreaterThan(0, $detail->filter('.cs-detail-section .cs-detail-field')->count(), $section);
        $this->get($outsider, "/admin/$section/$id", 404);
      }

      $snapshotPath = '/admin/snapshot/'.$snapshot->getId();
      $snapshotPage = $this->get($owner, $snapshotPath);
      $response = $snapshotPage->filter('pre[data-raw-response]');
      Assert::assertCount(1, $response);
      Assert::assertSame($snapshot->getRawData(), json_decode($response->attr('data-raw-response'), flags: JSON_THROW_ON_ERROR));
      Assert::assertCount(0, $snapshotPage->filter('form pre[data-raw-response]'));
      $this->get($owner, $snapshotPath.'/edit', 403);

      $label = $group->getName();
      $member->request('POST', self::BASE_URL.'/admin/source/'.$source->getId().'/duplicate');
      Assert::assertSame(403, $member->getResponse()->getStatusCode());
      $sourceIndex = $this->get($member, '/admin/source');
      Assert::assertStringContainsString($label, $sourceIndex->text());
      Assert::assertSame('1', $sourceIndex->filter(sprintf(
        'tr[data-id="%d"] .source-snapshot-count',
        $source->getId(),
      ))->text());
      $captureForm = $sourceIndex->filter(sprintf(
        'form[method="post"][action$="/admin/source/%d/create-snapshot"]',
        $source->getId(),
      ));
      Assert::assertCount(1, $captureForm->filter('button[data-action-confirmation="true"]'));
      Assert::assertCount(1, $sourceIndex->filter('#modal-action-confirmation'));
      Assert::assertStringNotContainsString($label, $this->get($outsider, '/admin/source')->text());
      $duplicateButton = $member->getCrawler()->filter('form[action$="/duplicate"] button[data-action-confirmation="true"]');
      Assert::assertCount(1, $duplicateButton);
      $sourceIndex = $member->submit($duplicateButton->form());
      Assert::assertContains('0', $sourceIndex->filter('.source-snapshot-count')->each(
        static fn (Crawler $cell): string => $cell->text(),
      ));
      Assert::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM source WHERE source_group_id = ?', [$group->getId()]));
      $reportRepository = new \App\Repository\AiComparisonReportRepository($connection);
      $reportRepository->save($comparison, $accounts['member'], '## Premier résultat');
      $reportRepository->save($comparison, $accounts['member'], '## Résultat enregistré');
      $analysisPath = '/admin/comparison/'.$comparison->getId().'/ai';
      $analysisPage = $this->get($member, $analysisPath);
      Assert::assertSame('## Résultat enregistré', $analysisPage->filter('textarea[aria-labelledby="ai-saved-title"]')->text());
      Assert::assertCount(0, $this->get($owner, $analysisPath)->filter('#ai-saved-title'));
      Assert::assertSame('/admin/comparison/'.$comparison->getId(), $analysisPage->filter('.cs-back-link')->attr('href'));
      Assert::assertSame('/admin/settings/ai', $this->get($member, '/admin/settings/ai/new')->filter('.cs-back-link')->attr('href'));

      $comparisonPage = $this->get($member, '/admin/comparison/'.$comparison->getId());
      Assert::assertCount(1, $comparisonPage->filter('.cs-detail-compare > .compare-main-data'));
      Assert::assertCount(1, $comparisonPage->filter('.cs-detail-compare > .compare-revert-data'));
      Assert::assertStringContainsString('Recalculer la comparaison', $comparisonPage->text());
      foreach (['snapshot1', 'snapshot2'] as $side) {
        $previewId = 'comparison-preview-'.$side;
        Assert::assertCount(1, $comparisonPage->filter('[data-bs-target="#'.$previewId.'"]'));
        $preview = $comparisonPage->filter('#'.$previewId);
        Assert::assertCount(1, $preview->filter('[data-copy-snapshot]'));
        Assert::assertSame($snapshot->getRawData(), json_decode(
          $preview->filter('textarea')->attr('data-snapshot-content'),
          flags: JSON_THROW_ON_ERROR,
        ));
      }

      $this->get($owner, $organizationPath);
      $owner->submitForm('Retirer');
      $this->get($member, '/admin/snapshot/'.$snapshot->getId(), 404);
      $this->get($member, '/admin/organization');
      $member->submitForm('Se déconnecter');
      Assert::assertSame(self::BASE_URL.'/login', $member->getRequest()->getUri());
    } finally {
      $connection->delete('source_group_comparison', ['id' => $groupComparison->getId()]);
      $connection->delete('comparison', ['id' => $comparison->getId()]);
      $connection->delete('snapshot', ['id' => $snapshot->getId()]);
      $connection->delete('source_group_snapshot', ['id' => $groupSnapshot->getId()]);
      $connection->delete('source', ['source_group_id' => $group->getId()]);
      $connection->delete('source_group', ['id' => $group->getId()]);
      $connection->delete('tag', ['id' => $tag->getId()]);
      $ownerId = $accounts['owner']->getId();
      $connection->executeStatement('DELETE FROM team WHERE organization_id IN (SELECT id FROM organization WHERE owner_id = ?)', [$ownerId]);
      $connection->delete('organization', ['owner_id' => $ownerId]);
      foreach ($accounts as $account) {
        $connection->delete('app_user', ['id' => $account->getId()]);
      }
      $kernel->shutdown();
    }
  }

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $this->get($client, '/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);
    Assert::assertSame(self::BASE_URL.'/admin', $client->getRequest()->getUri());
    Assert::assertSame(200, $client->getResponse()->getStatusCode());

    return $client;
  }

  private function get(HttpBrowser $client, string $path, int $status = 200): Crawler
  {
    $crawler = $client->request('GET', self::BASE_URL.$path);
    Assert::assertSame($status, $client->getResponse()->getStatusCode(), $path);

    return $crawler;
  }
}
