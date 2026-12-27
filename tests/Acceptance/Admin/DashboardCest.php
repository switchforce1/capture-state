<?php

declare(strict_types=1);

namespace Tests\Acceptance\Admin;

use App\Ai\AiProvider;
use App\Entity\Comparison;
use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Notification\ScheduleRunNotifier;
use App\Repository\ApiTokenRepository;
use App\Repository\NotificationRepository;
use Psr\Log\NullLogger;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\Tag;
use App\Entity\User;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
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
  private const PASSWORD = 'cheqgaps-test-password';

  public function dashboardRequiresLogin(AcceptanceTester $I): void
  {
    $I->amOnPage('/admin');
    $I->seeCurrentUrlEquals('/login');
    $I->see('Connexion à cheqGaps');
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
    foreach (['en' => 'Sign in to cheqGaps', 'es' => 'Iniciar sesión en cheqGaps', 'pt' => 'Iniciar sessão no cheqGaps'] as $locale => $heading) {
      $this->get($client, '/login?_locale='.$locale);
      // The cookie keeps the choice on the following pages.
      $page = $this->get($client, '/login');
      Assert::assertSame($locale, $page->filter('html')->attr('lang'));
      Assert::assertStringContainsString($heading, $page->text());
    }
    $this->get($client, '/?_locale=fr');
    Assert::assertStringContainsString('Connexion à cheqGaps', $this->get($client, '/login')->text());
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
    $snapshot = (new Snapshot())->setSource($source)->setRawData('{"private": true}')
      ->setStatusCode(200)->setResponseHeaders(['content-type' => ['application/json']]);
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
      // One avatar menu (desktop and responsive header) holds the account and settings links.
      Assert::assertCount(0, $dashboard->filter('.dropdown-settings-button'));
      Assert::assertCount(2, $dashboard->filter('.cs-user-menu'));
      $userMenu = $dashboard->filter('.navbar-custom-menu .cs-user-menu');
      Assert::assertSame('C', $userMenu->filter('.cs-user-trigger .cs-avatar')->text());
      Assert::assertSame($accounts['owner']->getUserIdentifier().' · Modifier vos préférences', $userMenu->filter('.cs-user-trigger')->attr('data-cs-hint'));
      Assert::assertCount(4, $userMenu->filter('a[href*="_locale="]'));
      Assert::assertCount(3, $userMenu->filter('a.dropdown-appearance-item'));
      Assert::assertCount(1, $userMenu->filter('a[href$="/admin/settings/ai"]'));
      Assert::assertStringContainsString('Déconnexion', $userMenu->text());
      Assert::assertCount(1, $userMenu->filter('.cs-cookie-settings'));
      Assert::assertCount(1, $dashboard->filter('dialog#cs-cookie-consent'));
      Assert::assertSame(self::BASE_URL.'/admin/source', $dashboard->selectLink('Sources')->attr('href'));
      Assert::assertSame(self::BASE_URL.'/admin/comparison', $dashboard->selectLink('Comparaisons de sources')->attr('href'));
      Assert::assertCount(1, $dashboard->filter(sprintf('.cs-recent a[href$="/admin/snapshot/%d"]', $snapshot->getId())));
      // Key figures, activity and top sources only count what the user can see.
      foreach (['sources' => 1, 'snapshots' => 1, 'comparisons' => 1, 'analyses' => 0] as $kpi => $total) {
        Assert::assertSame((string) $total, $dashboard->filter('.cs-kpi-'.$kpi.' [data-cs-count]')->attr('data-cs-count'), $kpi);
      }
      Assert::assertStringContainsString('+1', $dashboard->filter('.cs-kpi-snapshots .cs-kpi-trend')->text());
      Assert::assertCount(14, $dashboard->filter('.cs-chart-day'));
      Assert::assertSame('100%', preg_replace('/.*--h: ([0-9.]+%).*/', '$1', $dashboard->filter('.cs-chart-day.is-today .cs-series-snapshots')->attr('style')));
      Assert::assertCount(14, $dashboard->filter('.cs-activity table tbody tr'));
      Assert::assertCount(1, $dashboard->filter(sprintf('.cs-top-sources a[href$="/admin/source/%d"]', $source->getId())));
      Assert::assertCount(2, $dashboard->filter('time[data-cs-relative]'));
      $outsiderDashboard = $this->get($outsider, '/admin');
      Assert::assertSame('0', $outsiderDashboard->filter('.cs-kpi-snapshots [data-cs-count]')->attr('data-cs-count'));
      Assert::assertCount(0, $outsiderDashboard->filter('.cs-chart-day'));
      Assert::assertCount(0, $outsiderDashboard->filter('.cs-top-sources a'));
      Assert::assertCount(1, $dashboard->filter(sprintf('.cs-recent a[href$="/admin/comparison/%d"]', $comparison->getId())));

      foreach (['comparison', 'snapshot', 'source-group-snapshot', 'source-group-comparison', 'source-group', 'tag'] as $section) {
        $list = $this->get($owner, "/admin/$section");
        Assert::assertCount(1, $list->filter('[data-cs-grid] table.datagrid'), $section);
        Assert::assertGreaterThan(0, $list->filter('[data-cs-filters-form] [data-filter-name]')->count(), $section);
        Assert::assertSame('1', $list->filter('[data-cs-pager]')->attr('data-cs-count'), $section);
        Assert::assertSame('1 à 1 sur 1 résultat', $list->filter('.cs-pager-range')->text(), $section);
        Assert::assertCount(0, $list->filter('.action-filters-button'), $section);
      }
      // An unused filter selects nothing, so it is not applied along with the others.
      $filters = $this->get($owner, '/admin/source')->filter('[data-cs-filters-form]');
      foreach (['typeCode', 'method', 'sourceGroup'] as $filter) {
        Assert::assertCount(1, $filters->filter('select[name="filters['.$filter.'][value]"] option[value=""]'), $filter);
      }
      // The rows per page follow the URL, limited to the offered sizes.
      foreach (['10' => '10', '50' => '50', '5000' => '20', 'x' => '20'] as $asked => $applied) {
        $list = $this->get($owner, '/admin/tag?pageSize='.$asked);
        Assert::assertSame($applied, $list->filter('[data-cs-page-size] option[selected]')->attr('value'));
      }
      $list = $this->get($owner, '/admin/tag?pageSize=10&filters[label][comparison]=like&filters[label][value]=no-such-tag');
      Assert::assertCount(0, $list->filter('[data-cs-grid] tr[data-id]'));
      Assert::assertNotNull($list->filter('[data-cs-filters]')->attr('open'));
      Assert::assertSame('10', $list->filter('[data-cs-filters-form] input[name="pageSize"]')->attr('value'));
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
      // Its sources in the folder tree, see templates/admin/source_group/_folders.html.twig.
      Assert::assertCount(1, $groupDetail->filter(sprintf('#folders #source-%1$d a[href$="/admin/source/%1$d?back=collection"]', $source->getId())));
      $groupSources = $owner->click($groupDetail->selectLink('Voir les sources')->link());
      Assert::assertCount(1, $groupSources->filter(sprintf('tr[data-id="%d"]', $source->getId())));
      $groupSnapshotDetail = $this->get($owner, '/admin/source-group-snapshot/'.$groupSnapshot->getId());
      $groupSnapshotSnapshots = $owner->click($groupSnapshotDetail->selectLink('Voir les captures')->link());
      Assert::assertCount(1, $groupSnapshotSnapshots->filter(sprintf('tr[data-id="%d"]', $snapshot->getId())));
      $newSource = $this->get($owner, '/admin/source/new');
      Assert::assertStringContainsString('Créer "Source"', $newSource->text());
      Assert::assertSame(['JSON_URL', 'HTML_URL', 'XML_URL', 'WEB_PAGE'], $newSource->filter('select[name="Source[typeCode]"] option')->each(
        static fn (Crawler $option): string => $option->attr('value'),
      ));
      Assert::assertSame('JSON_URL', $newSource->filter('select[name="Source[typeCode]"] option[selected]')->attr('value'));
      $sourceRow = $this->get($owner, '/admin/source')->filter(sprintf('tr[data-id="%d"]', $source->getId()));
      Assert::assertStringContainsString('JSON', $sourceRow->text());
      Assert::assertStringNotContainsString('JSON_URL', $sourceRow->text());
      Assert::assertStringContainsString('Guide d’utilisation', $this->get($owner, '/admin/documentation/guide')->text());
      // The guide says the secrets of a source are encrypted.
      Assert::assertStringContainsString('sont chiffrés en base', $owner->getCrawler()->filter('.guide-section--setup')->text());
      // The guide explains how to connect an AI assistant to the MCP server.
      $mcpGuide = $owner->getCrawler()->filter('section#mcp');
      Assert::assertStringContainsString('Connecter un assistant IA (MCP)', $mcpGuide->filter('h2')->text());
      Assert::assertCount(1, $mcpGuide->filter('a[href$="/admin/api-tokens"]'));
      Assert::assertSame('claude mcp add --transport http cheqgaps '.self::BASE_URL.'/mcp --header "Authorization: Bearer cs_…"', $mcpGuide->filter('pre code')->eq(0)->text());
      Assert::assertSame(self::BASE_URL.'/mcp', json_decode($mcpGuide->filter('pre code')->eq(1)->text(), true)['mcpServers']['cheqgaps']['url']);
      // The capture list offers to capture a source; the page lists only the user's sources.
      // A capture with verification results shows passed / total in the list.
      $connection->update('snapshot', ['check_results' => json_encode([
        ['source' => 'a', 'rule' => ['kind' => 'ai', 'value' => 'x'], 'passed' => true, 'reason' => 'ok', 'actual' => null],
        ['source' => 'a', 'rule' => ['kind' => 'path', 'path' => 'b'], 'passed' => false, 'reason' => null, 'actual' => ['nested' => 1]],
      ])], ['id' => $snapshot->getId()]);
      $snapshotList = $this->get($owner, '/admin/snapshot');
      Assert::assertSame('1 / 2', $snapshotList->filter(sprintf('tr[data-id="%d"] .badge-danger', $snapshot->getId()))->text());
      $connection->update('snapshot', ['check_results' => null], ['id' => $snapshot->getId()]);
      Assert::assertCount(1, $snapshotList->filter('.global-actions a[href$="/admin/snapshot/capture"]'));
      $capturePage = $owner->click($snapshotList->filter('.global-actions a[href$="/admin/snapshot/capture"]')->link());
      Assert::assertCount(1, $capturePage->filter(sprintf('select[name="source"] option[value="%d"]', $source->getId())));
      Assert::assertCount(0, $this->get($outsider, '/admin/snapshot/capture')->filter(sprintf('option[value="%d"]', $source->getId())));
      $countSnapshots = static fn (): int => (int) $connection->fetchOne('SELECT count(*) FROM snapshot WHERE source_id = ?', [$source->getId()]);
      $before = $countSnapshots();
      // The test endpoint does not answer: the error is shown and nothing is saved.
      $capturePage = $owner->submitForm('Capturer', ['source' => (string) $source->getId()]);
      Assert::assertStringContainsString('Impossible d’interroger la source', $capturePage->filter('.alert-danger')->text());
      Assert::assertSame($before, $countSnapshots());
      $outsider->request('POST', self::BASE_URL.'/admin/snapshot/capture', [
        'source' => (string) $source->getId(),
        '_token' => $this->get($outsider, '/admin/snapshot/capture')->filter('input[name="_token"]')->attr('value'),
      ]);
      Assert::assertSame(404, $outsider->getResponse()->getStatusCode());

      $this->schedulesAreLimited($owner, $outsider, $connection, $group, $marker, $accounts['owner']);
      $this->testsWebJourneys($owner, $outsider, $manager, $group, $source, $marker);
      $this->apiAndMcpReachOnlyTheUsersData($owner, $outsider, $connection, $source, $snapshot, $accounts['outsider']);
      $this->comparesCapturesOfTwoSources($owner, $outsider, $manager, $source, $snapshot, $marker);
      $this->savingIsConfirmed($owner, $connection, $marker);

      $this->get($owner, '/admin/organizations');
      Assert::assertSame(self::BASE_URL.'/admin/organization', $owner->getRequest()->getUri());
      $this->get($owner, '/admin/organization/new');
      $owner->submitForm('Créer', ['Organization[name]' => $marker]);
      $organizationPath = (string) parse_url($owner->getRequest()->getUri(), PHP_URL_PATH);
      Assert::assertMatchesRegularExpression('#^/admin/organization/\d+$#', $organizationPath);
      $owner->submitForm('Créer un groupe', ['name' => 'Équipe de capture']);
      // The members of a group are on its own page, opened from its card.
      $owner->click($owner->getCrawler()->selectLink('Voir le groupe')->link());
      $teamPath = (string) parse_url($owner->getRequest()->getUri(), PHP_URL_PATH);
      Assert::assertMatchesRegularExpression('#^/admin/organizations/teams/\d+$#', $teamPath);
      $owner->submitForm('Ajouter le membre', ['email' => $accounts['member']->getUserIdentifier()]);
      $owner->submitForm('Rattacher au groupe', ['source_group' => (string) $group->getId()]);
      Assert::assertSame($teamPath, parse_url($owner->getRequest()->getUri(), PHP_URL_PATH));
      Assert::assertCount(1, $owner->getCrawler()->filter('[data-cs-list="members"] tr[data-cs-role="editor"]'));
      Assert::assertCount(1, $owner->getCrawler()->filter(sprintf('[data-cs-list="collections"] tr a[href$="/admin/source-group/%d"]', $group->getId())));
      $organizationPage = $this->get($owner, $organizationPath);
      Assert::assertCount(1, $organizationPage->filter('article.cs-team'));
      Assert::assertStringNotContainsString($accounts['member']->getUserIdentifier(), $organizationPage->filter('article.cs-team')->text());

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
      // The organization filter only offers the user's own organizations.
      $organizationChoices = fn (HttpBrowser $client): string => $this->get($client, '/admin/source-group')
        ->filter('select[name="filters[organization][value]"]')->text();
      Assert::assertStringContainsString($marker, $organizationChoices($owner));
      Assert::assertStringContainsString($marker, $organizationChoices($member));
      Assert::assertStringNotContainsString($marker, $organizationChoices($outsider));
      $memberView = $this->get($member, $organizationPath);
      Assert::assertStringContainsString('Équipe de capture', $memberView->text());
      Assert::assertCount(0, $memberView->filter('form[action*="/admin/organizations/"]'));
      $memberTeam = $this->get($member, $teamPath);
      Assert::assertStringContainsString($accounts['member']->getUserIdentifier(), $memberTeam->filter('[data-cs-list="members"] [data-cs-grid]')->text());
      Assert::assertCount(0, $memberTeam->filter('form[method="post"][action*="/admin/organizations/"]'));
      $this->get($outsider, $teamPath, 404);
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
      Assert::assertCount(1, $snapshotPage->filter('.snapshot-http [data-http-status="200"]'));
      Assert::assertSame('application/json', $snapshotPage->filter('.snapshot-http-headers td')->text());
      $this->get($owner, $snapshotPath.'/edit', 403);
      $this->asksAiAboutCapture($owner, $member, $outsider, $connection, $snapshot, $marker);
      $this->asksAiAboutComparison($owner, $member, $outsider, $connection, $comparison, $marker);

      // Testing the endpoint opens a preview of the capture in a modal of the edit and detail pages and records nothing.
      $snapshotCount = (int) $connection->fetchOne('SELECT COUNT(*) FROM snapshot WHERE source_id = ?', [$source->getId()]);
      $detailPage = $this->get($owner, '/admin/source/'.$source->getId());
      Assert::assertCount(1, $detailPage->filter('#cs-source-test-modal [data-cs-source-test-body]'));
      Assert::assertCount(1, $detailPage->filter('#cs-source-test-modal .modal-header button.btn-close[data-bs-dismiss="modal"]'));
      $detailButton = $detailPage->filter(sprintf('form[action$="/admin/source/%d/test-endpoint"] button[data-cs-source-test]', $source->getId()));
      Assert::assertCount(1, $detailButton);
      $preview = $owner->submit($detailButton->form(), [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
      Assert::assertStringContainsString('https://example.test/data', $preview->filter('.cs-source-test-request')->text());
      $editPage = $this->get($owner, '/admin/source/'.$source->getId().'/edit');
      Assert::assertCount(1, $editPage->filter('#cs-source-test-modal [data-cs-source-test-body]'));
      $testButton = $editPage->filter(sprintf('form[action$="/admin/source/%d/test-endpoint"] button[data-cs-source-test]:not([form])', $source->getId()));
      Assert::assertCount(1, $testButton);
      $preview = $owner->submit($testButton->form(), [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
      Assert::assertSame(200, $owner->getResponse()->getStatusCode());
      Assert::assertStringNotContainsString('<html', $owner->getResponse()->getContent());
      Assert::assertStringContainsString('https://example.test/data', $preview->filter('.cs-source-test-request')->text());
      Assert::assertCount(1, $preview->filter('form[data-cs-source-test][action$="/test-endpoint"]'));
      Assert::assertSame(1, $preview->filter('.alert-danger')->count() + $preview->filter('.snapshot-http')->count());
      // Without the script, the same preview is a page.
      $page = $owner->submit($testButton->form());
      Assert::assertCount(1, $page->filter('html .cs-source-test .cs-source-test-request'));
      Assert::assertSame($snapshotCount, (int) $connection->fetchOne('SELECT COUNT(*) FROM snapshot WHERE source_id = ?', [$source->getId()]));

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
      // Every analysis is kept; everyone who sees the comparison sees the history, newest first.
      $analyses = new \App\Repository\AiComparisonAnalysisRepository($connection);
      $first = $analyses->record($comparison, $accounts['member'], 'diff', 'openai', 'gpt-test', 'fr', '## Premier résultat');
      $connection->executeStatement("UPDATE ai_comparison_analysis SET created_at = created_at - INTERVAL '1 hour' WHERE id = ?", [$first]);
      $unsafe = "## Second résultat\n\n<script>alert(1)</script>\n\n[lien](javascript:alert(1)) **important**";
      $latest = $analyses->record($comparison, $accounts['owner'], 'captures', 'anthropic', 'claude-test', 'en', $unsafe);
      $analysisPath = '/admin/comparison/'.$comparison->getId().'/ai';
      $analysisPage = $this->get($member, $analysisPath);
      Assert::assertSame([$unsafe, '## Premier résultat'], $analysisPage->filter('.cs-ai-history-markdown')->each(
        static fn (Crawler $markdown): string => $markdown->text(null, false),
      ));
      // Formatted by default, the Markdown source on demand; the provider's HTML and risky links are neutralised.
      $rendered = $analysisPage->filter('#analysis-'.$latest.' [data-cs-ai-panel="rendered"]');
      Assert::assertSame('Second résultat', $rendered->filter('h2')->text());
      Assert::assertSame('important', $rendered->filter('strong')->text());
      Assert::assertCount(0, $rendered->filter('script'));
      Assert::assertStringContainsString('<script>alert(1)</script>', $rendered->text());
      Assert::assertCount(0, $rendered->filter('a[href^="javascript"]'));
      Assert::assertSame('', $analysisPage->filter('#analysis-'.$latest.' [data-cs-ai-panel="source"]')->attr('hidden'));
      Assert::assertCount(2, $analysisPage->filter('#analysis-'.$latest.' [data-cs-ai-view]'));
      Assert::assertCount(1, $analysisPage->filter('#analysis-'.$latest.'[open]'));
      Assert::assertStringContainsString($accounts['owner']->getUserIdentifier(), $analysisPage->filter('#analysis-'.$latest)->text());
      // Only the author can delete an analysis.
      Assert::assertCount(1, $analysisPage->filter('[data-bs-target="#ai-delete-'.$first.'"]'));
      Assert::assertCount(0, $analysisPage->filter('[data-bs-target="#ai-delete-'.$latest.'"]'));
      $historyPage = $this->get($owner, '/admin/comparison/'.$comparison->getId().'/ai/history?analysis='.$first);
      Assert::assertCount(2, $historyPage->filter('.cs-ai-history-item'));
      Assert::assertCount(1, $historyPage->filter('#analysis-'.$first.'[open]'));
      // The history is shown on the detail page itself, without a header button.
      Assert::assertCount(0, $this->get($owner, '/admin/comparison/'.$comparison->getId())->filter('a[href$="/comparison/'.$comparison->getId().'/ai/history"]'));
      $member->submit($analysisPage->filter('#ai-delete-'.$first.' form')->form());
      Assert::assertSame(self::BASE_URL.$analysisPath.'?mode=captures', $member->getRequest()->getUri());
      Assert::assertSame(1, $analyses->countFor($comparison));
      Assert::assertSame('/admin/comparison/'.$comparison->getId(), $analysisPage->filter('.cs-back-link')->attr('href'));
      $newConnector = $this->get($member, '/admin/settings/ai/new');
      Assert::assertSame('/admin/settings/ai', $newConnector->filter('.cs-back-link')->attr('href'));
      // Suggested models, those of the first provider shown.
      Assert::assertSame(['openai'], $newConnector->filter('[data-cs-models]:not([hidden])')->extract(['data-cs-models']));
      Assert::assertSame(array_keys(AiProvider::Claude->suggestedModels()), $newConnector->filter('[data-cs-models="claude"] [data-cs-model]')->extract(['data-cs-model']));
      Assert::assertStringContainsString('le plus performant', $newConnector->filter('[data-cs-models="openai"]')->text());

      $comparisonPage = $this->get($member, '/admin/comparison/'.$comparison->getId());
      // The technical comparison and the AI history fold on the detail page.
      Assert::assertCount(1, $comparisonPage->filter('details#technical-comparison[open] .cs-detail-compare'));
      Assert::assertCount(1, $comparisonPage->filter('details#ai-history[open]'));
      Assert::assertCount(1, $comparisonPage->filter('#ai-history .cs-ai-history-item'));
      Assert::assertCount(1, $comparisonPage->filter('.cs-detail-compare > .compare-main-data'));
      Assert::assertCount(1, $comparisonPage->filter('.cs-detail-compare > .compare-revert-data'));
      Assert::assertStringContainsString('Recalculer la comparaison', $comparisonPage->text());
      foreach (['snapshot1', 'snapshot2'] as $side) {
        $previewId = 'comparison-preview-'.$side;
        Assert::assertCount(1, $comparisonPage->filter('[data-bs-target="#'.$previewId.'"]'));
        $preview = $comparisonPage->filter('#'.$previewId);
        Assert::assertCount(1, $preview->filter('[data-copy-snapshot]'));
        Assert::assertCount(1, $preview->filter('.snapshot-http [data-http-status="200"]'));
        Assert::assertSame($snapshot->getRawData(), json_decode(
          $preview->filter('textarea')->attr('data-snapshot-content'),
          flags: JSON_THROW_ON_ERROR,
        ));
      }

      $this->get($owner, $teamPath);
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

  /** A "web page" source holds journeys, whose tests show their steps and screenshots to those who can see the source. */
  private function testsWebJourneys(HttpBrowser $owner, HttpBrowser $outsider, EntityManagerInterface $manager, SourceGroup $group, Source $jsonSource, string $marker): void
  {
    $connection = $manager->getConnection();
    $webPage = (new Source())->setLabel("$marker-web")->setUrl('https://example.test/shop')->setTypeCode('WEB_PAGE');
    $group->addSource($webPage);
    $manager->persist($webPage);
    $manager->flush();
    try {
      // The source's pages lead to its journeys, a JSON source's do not.
      $sourcePage = $this->get($owner, '/admin/source/'.$webPage->getId());
      Assert::assertStringContainsString('Page web', $sourcePage->filter('.cs-detail-fields')->text());
      Assert::assertCount(1, $sourcePage->selectLink('Nouveau parcours'));
      Assert::assertCount(0, $this->get($owner, '/admin/source/'.$jsonSource->getId())->selectLink('Nouveau parcours'));

      $new = $this->get($owner, '/admin/web-journey/new?source='.$webPage->getId());
      $options = $new->filter('select[name="WebJourney[source]"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));
      Assert::assertContains((string) $webPage->getId(), $options);
      Assert::assertNotContains((string) $jsonSource->getId(), $options);
      Assert::assertSame((string) $webPage->getId(), $new->filter('select[name="WebJourney[source]"] option[selected]')->attr('value'));
      $create = fn (string $mode): Crawler => $owner->submit($this->get($owner, '/admin/web-journey/new?source='.$webPage->getId())
        ->selectButton('Créer')->form()->disableValidation()->setValues([
          'WebJourney[name]' => "$marker-journey", 'WebJourney[mode]' => $mode,
          'WebJourney[script]' => 'page.click("text=Panier"); expectText("h1", "Panier");',
        ]));
      Assert::assertStringContainsString('Choisissez le connecteur IA qui suivra la description.', $create('ai')->text());
      $create('script');
      $journey = $connection->fetchAssociative('SELECT * FROM web_journey WHERE name = ?', ["$marker-journey"]);
      Assert::assertSame(['script', null], [$journey['mode'], $journey['ai_connector_id']]);
      $path = '/admin/web-journey/'.$journey['id'];
      $detail = $this->get($owner, $path);
      Assert::assertStringContainsString('expectText("h1", "Panier");', $detail->filter('.cs-journey-script-view')->text());
      Assert::assertStringContainsString('Aucun test pour le moment', $detail->filter('[data-cs-journey-runs]')->text());
      Assert::assertStringNotContainsString('Connecteur IA', $detail->filter('.cs-detail-fields')->text());
      // A description shows its connector by name, or that it is gone.
      $connection->update('web_journey', ['mode' => 'ai', 'ai_connector_id' => 999999999], ['id' => $journey['id']]);
      Assert::assertStringContainsString('Connecteur supprimé', $this->get($owner, $path)->filter('.cs-detail-fields')->text());
      $connection->update('web_journey', ['mode' => 'script', 'ai_connector_id' => null], ['id' => $journey['id']]);

      // A test in progress: its steps and screenshots, live until it ends.
      $connection->insert('web_journey_run', [
        'journey_id' => $journey['id'], 'status' => 'running', 'mode' => 'script', 'locale' => 'fr',
        'queued_at' => (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
        'steps' => json_encode([
          ['index' => 1, 'action' => 'goto', 'target' => 'https://example.test/shop', 'value' => null, 'note' => null, 'passed' => true, 'error' => null, 'url' => 'https://example.test/shop', 'title' => 'Boutique', 'screenshot' => true],
          ['index' => 2, 'action' => 'click', 'target' => 'text=Panier', 'value' => null, 'note' => null, 'passed' => false, 'error' => 'journey.error.navigation_refused', 'url' => 'https://example.test/shop', 'title' => 'Boutique', 'screenshot' => false],
        ]),
      ]);
      $runId = (int) $connection->lastInsertId();
      $connection->executeStatement('INSERT INTO web_journey_screenshot (run_id, step, image) VALUES (?, 1, ?)', [$runId, "\xFF\xD8\xFF\xE0jpeg"], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::LARGE_OBJECT]);
      $run = $this->get($owner, $path)->filter('#run-'.$runId);
      Assert::assertCount(1, $run->filter('[data-cs-live]'));
      Assert::assertCount(2, $run->filter('.cs-journey-step'));
      Assert::assertCount(1, $run->filter('.cs-journey-step.is-failed'));
      Assert::assertStringContainsString('Seules les adresses http et https peuvent être ouvertes.', $run->text());
      $image = $run->filter('.cs-journey-step-shot img')->attr('src');
      // Each screenshot opens enlarged in the viewer, outside the refreshed block.
      Assert::assertSame($image, $run->filter('[data-cs-journey-shot]')->attr('href'));
      Assert::assertSame((string) $runId, $run->filter('[data-cs-journey-shot]')->attr('data-run'));
      Assert::assertCount(1, $owner->getCrawler()->filter('[data-cs-journey-viewer]'));
      Assert::assertCount(0, $owner->getCrawler()->filter('[data-cs-journey-runs] [data-cs-journey-viewer]'));
      $this->get($owner, $image);
      Assert::assertSame('image/jpeg', $owner->getResponse()->getHeader('Content-Type'));
      $this->get($owner, str_replace('/steps/1/', '/steps/2/', $image), 404);
      $this->get($outsider, $path, 404);
      $this->get($outsider, $image, 404);
      $this->get($outsider, '/admin/web-journey/new?source='.$webPage->getId());
      Assert::assertCount(0, $outsider->getCrawler()->filter('select[name="WebJourney[source]"] option[value="'.$webPage->getId().'"]'));

      // A test that runs or waits can be stopped: the worker closes a running one at its next check.
      $owner->submit($this->get($owner, $path)->filter('#run-'.$runId.' [data-cs-journey-stop]')->form());
      Assert::assertStringContainsString('est demandé', $owner->getCrawler()->text());
      Assert::assertSame(['running', true], array_values($connection->fetchNumeric('SELECT status, stop_requested_at IS NOT NULL FROM web_journey_run WHERE id = ?', [$runId])));
      $run = $this->get($owner, $path)->filter('#run-'.$runId);
      Assert::assertStringContainsString('Arrêt demandé', $run->text());
      Assert::assertCount(0, $run->filter('[data-cs-journey-stop]'));
      Assert::assertCount(1, $owner->getCrawler()->filter('[data-cs-journey-stop-modal]'));
      $connection->update('web_journey_run', ['status' => 'error', 'finished_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')], ['id' => $runId]);
      $connection->insert('web_journey_run', [
        'journey_id' => $journey['id'], 'status' => 'queued', 'mode' => 'script', 'locale' => 'fr',
        'queued_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'steps' => '[]',
      ]);
      $queuedId = (int) $connection->lastInsertId();
      $form = $this->get($owner, $path)->filter('#run-'.$queuedId.' [data-cs-journey-stop]')->form();
      $owner->submit($form);
      // A waiting test is stopped at once; stopping it again changes nothing.
      Assert::assertSame(['stopped', 'journey.error.stopped'], array_values($connection->fetchNumeric('SELECT status, error FROM web_journey_run WHERE id = ?', [$queuedId])));
      Assert::assertStringContainsString('Arrêté', $owner->getCrawler()->filter('#run-'.$queuedId)->text());
      Assert::assertStringContainsString('Test arrêté à la demande.', $owner->getCrawler()->filter('#run-'.$queuedId)->text());
      $owner->submit($form);
      Assert::assertStringContainsString('est déjà terminé', $owner->getCrawler()->text());
      $connection->delete('web_journey_run', ['id' => $queuedId]);

      // One test at a time.
      $connection->update('web_journey_run', ['status' => 'running', 'finished_at' => null], ['id' => $runId]);
      $this->get($owner, $path);
      Assert::assertStringContainsString('est déjà en attente ou en cours', $owner->submitForm('Tester le parcours')->text());
      $connection->delete('web_journey_run', ['journey_id' => $journey['id']]);
      $this->get($owner, $path);
      Assert::assertStringContainsString('est lancé', $owner->submitForm('Tester le parcours')->text());
      Assert::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM web_journey_run WHERE journey_id = ?', [$journey['id']]));

      $this->schedulesAJourney($owner, $outsider, $connection, (int) $journey['id'], $marker);
      $this->scenariosChainJourneysAndCaptures($owner, $outsider, $manager, $group, (int) $journey['id'], $webPage, $jsonSource, $marker);
    } finally {
      // The journeys, their runs and screenshots go with the source.
      $connection->delete('source', ['id' => $webPage->getId()]);
    }
  }

  /** A scenario runs journeys and captures in order; it needs access to its collection and to the source of each step. */
  private function scenariosChainJourneysAndCaptures(HttpBrowser $owner, HttpBrowser $outsider, EntityManagerInterface $manager, SourceGroup $group, int $journeyId, Source $webPage, Source $jsonSource, string $marker): void
  {
    $connection = $manager->getConnection();
    $privateGroup = (new SourceGroup())->setName("$marker-scenario-private");
    $manager->persist($privateGroup);
    $manager->flush();
    try {
      $new = $this->get($owner, '/admin/scenario/new');
      Assert::assertCount(1, $new->filter('.cs-scenario-step'), 'A new scenario starts with one step to fill in.');
      Assert::assertStringContainsString('Attention : avec la session partagée', $new->filter('[data-cs-scenario-shared]')->text());
      $form = $new->selectButton('Créer')->form()->disableValidation();
      $form->setValues(['Scenario[name]' => "$marker-scenario", 'Scenario[sourceGroup]' => (string) $group->getId()]);
      Assert::assertStringContainsString('Choisissez le parcours à tester.', $owner->submit($form)->filter('.cs-scenario-step')->text());

      // A second step, as the collection's script would add it.
      $values = $form->getPhpValues();
      $values['Scenario']['steps'][0] = ['kind' => 'journey', 'journey' => (string) $journeyId];
      $values['Scenario']['steps'][1] = ['kind' => 'capture', 'source' => (string) $jsonSource->getId(), 'journey' => (string) $journeyId];
      $values['Scenario']['onFailure'] = 'continue';
      $values['Scenario']['sharedSession'] = '1';
      // A value handed on to the next steps needs a named step and a readable origin.
      $values['Scenario']['steps'][1] += ['name' => '', 'extractionsText' => "first = items[0].id\nlink = text:#a"];
      $invalid = $owner->request('POST', $form->getUri(), $values)->filter('.cs-scenario-step')->eq(1)->text();
      Assert::assertStringContainsString('Ligne 2 : une capture lit un chemin du contenu', $invalid);
      Assert::assertStringContainsString('Nommez l’étape pour transmettre ses valeurs.', $invalid);
      $values['Scenario']['steps'][1] = ['name' => 'orders', 'extractionsText' => 'first = items[0].id'] + $values['Scenario']['steps'][1];
      $owner->request('POST', $form->getUri(), $values);
      $scenario = $connection->fetchAssociative('SELECT * FROM scenario WHERE name = ?', ["$marker-scenario"]);
      Assert::assertSame(['continue', true], [$scenario['on_failure'], (bool) $scenario['shared_session']]);
      Assert::assertSame(
        [[1, 'journey', $journeyId, null], [2, 'capture', null, $jsonSource->getId()]],
        array_map(static fn (array $step): array => [(int) $step['position'], $step['kind'], $step['journey_id'] === null ? null : (int) $step['journey_id'], $step['source_id'] === null ? null : (int) $step['source_id']],
          $connection->fetchAllAssociative('SELECT * FROM scenario_step WHERE scenario_id = ? ORDER BY position', [$scenario['id']])),
        'What a step\'s kind does not use is dropped.',
      );
      Assert::assertSame(
        [[null, []], ['orders', [['name' => 'first', 'from' => 'content', 'path' => 'items[0].id']]]],
        array_map(static fn (array $step): array => [$step['name'], json_decode($step['extractions'], true)],
          $connection->fetchAllAssociative('SELECT name, extractions FROM scenario_step WHERE scenario_id = ? ORDER BY position', [$scenario['id']])),
      );

      $path = '/admin/scenario/'.$scenario['id'];
      $detail = $this->get($owner, $path);
      Assert::assertCount(1, $detail->filter(sprintf('.cs-scenario-steps a[href$="/admin/web-journey/%d"]', $journeyId)));
      Assert::assertCount(1, $detail->filter(sprintf('.cs-scenario-steps a[href$="/admin/source/%d"]', $jsonSource->getId())));
      Assert::assertStringContainsString('Valeur transmise : {{steps.orders.first}}', $detail->filter('.cs-scenario-steps')->text());
      Assert::assertSame('first = items[0].id', $this->get($owner, $path.'/edit')->filter('textarea[name="Scenario[steps][1][extractionsText]"]')->text());
      Assert::assertStringContainsString('chaque étape dépend des précédentes', $detail->filter('.cs-detail-fields')->text());
      Assert::assertStringContainsString('Aucune exécution pour le moment', $detail->filter('[data-cs-scenario-runs]')->text());
      $this->get($outsider, $path, 404);
      Assert::assertStringContainsString('2 étapes', $this->get($owner, '/admin/scenario')->filter('[data-cs-grid]')->text());

      // Every step's source must be accessible, like both sources of a comparison.
      $connection->update('source', ['source_group_id' => $privateGroup->getId()], ['id' => $webPage->getId()]);
      $this->get($owner, $path, 404);
      $connection->update('source', ['source_group_id' => $group->getId()], ['id' => $webPage->getId()]);

      // One run at a time.
      $this->get($owner, $path);
      Assert::assertStringContainsString('est lancé', $owner->submitForm('Lancer le scénario')->text());
      Assert::assertSame('queued', $connection->fetchOne('SELECT status FROM scenario_run WHERE scenario_id = ?', [$scenario['id']]));
      Assert::assertCount(1, $owner->getCrawler()->filter('[data-cs-scenario-runs] [data-cs-live]'));
      $this->get($owner, $path);
      Assert::assertStringContainsString('déjà en attente ou en cours', $owner->submitForm('Lancer le scénario')->text());

      // A finished run: each step with its outcome and links.
      $snapshotId = (int) $connection->fetchOne('SELECT id FROM snapshot WHERE source_id = ? ORDER BY id LIMIT 1', [$jsonSource->getId()]);
      $connection->update('scenario_run', [
        'status' => 'failed', 'started_at' => (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), 'finished_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        'steps' => json_encode([
          ['position' => 1, 'kind' => 'journey', 'label' => "$marker-journey", 'status' => 'failed', 'message' => 'journey.error.navigation_refused', 'journey_id' => $journeyId, 'journey_run_id' => 1, 'snapshot_id' => null, 'status_code' => null, 'duration' => 4],
          ['position' => 2, 'kind' => 'capture', 'label' => $jsonSource->getLabel(), 'status' => 'passed', 'message' => null, 'journey_id' => null, 'journey_run_id' => null, 'snapshot_id' => $snapshotId, 'status_code' => 200, 'duration' => 1, 'values' => ['steps.orders.first']],
        ]),
      ], ['scenario_id' => $scenario['id']]);
      $run = $this->get($owner, $path)->filter('[data-cs-scenario-runs] li[id^="run-"]');
      Assert::assertCount(0, $run->filter('[data-cs-live]'));
      Assert::assertStringContainsString('1 étape(s) réussie(s) sur 2', $run->text());
      Assert::assertStringContainsString('Seules les adresses http et https peuvent être ouvertes.', $run->text());
      Assert::assertCount(1, $run->filter(sprintf('a[href$="/admin/web-journey/%d#run-1"]', $journeyId)));
      Assert::assertCount(1, $run->filter(sprintf('a[href$="/admin/snapshot/%d"]', $snapshotId)));
      Assert::assertStringContainsString('Valeur transmise : {{steps.orders.first}}', $run->text());

      // Scheduled like a journey.
      $newSchedule = $this->get($owner, '/admin/capture-schedule/new?scenario='.$scenario['id']);
      Assert::assertSame('scenario', $newSchedule->filter('input[name="CaptureSchedule[targetType]"][checked]')->attr('value'));
      Assert::assertSame((string) $scenario['id'], $newSchedule->filter('select[name="CaptureSchedule[scenario]"] option[selected]')->attr('value'));
      $owner->submit($newSchedule->selectButton('Créer')->form()->disableValidation()->setValues([
        'CaptureSchedule[name]' => "$marker-scenario-schedule", 'CaptureSchedule[timezone]' => 'Europe/Paris',
        'CaptureSchedule[cronExpression][mode]' => 'daily', 'CaptureSchedule[cronExpression][time]' => '06:00',
      ]));
      $schedule = $connection->fetchAssociative('SELECT * FROM capture_schedule WHERE name = ?', ["$marker-scenario-schedule"]);
      Assert::assertSame(['scenario', (int) $scenario['id'], null, 'none'], [$schedule['target_type'], (int) $schedule['scenario_id'], $schedule['web_journey_id'], $schedule['comparison_mode']]);
      $scheduleDetail = $this->get($owner, '/admin/capture-schedule/'.$schedule['id']);
      Assert::assertCount(1, $scheduleDetail->selectLink('Voir le scénario'));
      Assert::assertStringContainsString('Sans objet pour un scénario', $scheduleDetail->filter('.cs-detail-fields')->text());
      $this->get($outsider, '/admin/capture-schedule/'.$schedule['id'], 404);
    } finally {
      // Its steps, runs and schedules go with it.
      $connection->delete('scenario', ['name' => "$marker-scenario"]);
      $connection->update('source', ['source_group_id' => $group->getId()], ['id' => $webPage->getId()]);
      $connection->delete('source_group', ['id' => $privateGroup->getId()]);
    }
  }

  /** A schedule can test a journey: no capture step then, and its tests join the journey's history. */
  private function schedulesAJourney(HttpBrowser $owner, HttpBrowser $outsider, Connection $connection, int $journeyId, string $marker): void
  {
    $journeyPath = '/admin/web-journey/'.$journeyId;
    Assert::assertCount(1, $this->get($owner, $journeyPath)->filter(sprintf('a[href*="/admin/capture-schedule/new?journey=%d"]', $journeyId)));
    $new = $this->get($owner, '/admin/capture-schedule/new?journey='.$journeyId);
    Assert::assertSame('journey', $new->filter('input[name="CaptureSchedule[targetType]"][checked]')->attr('value'));
    Assert::assertSame((string) $journeyId, $new->filter('select[name="CaptureSchedule[webJourney]"] option[selected]')->attr('value'));
    Assert::assertCount(0, $this->get($outsider, '/admin/capture-schedule/new?journey='.$journeyId)->filter(sprintf('select[name="CaptureSchedule[webJourney]"] option[value="%d"]', $journeyId)));

    $create = function (string $journey) use ($owner, $marker): Crawler {
      $form = $this->get($owner, '/admin/capture-schedule/new')->selectButton('Créer')->form()->disableValidation()->setValues([
        'CaptureSchedule[name]' => "$marker-journey", 'CaptureSchedule[timezone]' => 'Europe/Paris',
        'CaptureSchedule[cronExpression][mode]' => 'daily', 'CaptureSchedule[cronExpression][time]' => '07:00',
        'CaptureSchedule[targetType]' => 'journey', 'CaptureSchedule[webJourney]' => $journey,
        // Left from the capture steps: dropped.
        'CaptureSchedule[comparisonMode]' => 'previous', 'CaptureSchedule[aiAnalysis]' => true,
      ]);

      return $owner->submit($form);
    };
    Assert::assertStringContainsString('Choisissez le parcours à tester.', $create('')->filter('.cs-wizard-step-target')->text());
    $create((string) $journeyId);
    $schedule = $connection->fetchAssociative('SELECT * FROM capture_schedule WHERE name = ?', ["$marker-journey"]);
    Assert::assertSame(
      ['journey', $journeyId, null, null, 'none', false],
      [$schedule['target_type'], (int) $schedule['web_journey_id'], $schedule['source_id'], $schedule['source_group_id'], $schedule['comparison_mode'], (bool) $schedule['ai_analysis']],
    );

    $path = '/admin/capture-schedule/'.$schedule['id'];
    $detail = $this->get($owner, $path);
    Assert::assertCount(1, $detail->filter(sprintf('.cs-detail-fields a[href$="%s"]', $journeyPath)));
    Assert::assertStringContainsString('Sans objet pour un parcours', $detail->filter('.cs-detail-fields')->text());
    Assert::assertStringNotContainsString('Vérifications', $detail->filter('.cs-detail-fields')->text());
    Assert::assertCount(1, $detail->selectLink('Voir le parcours'));
    Assert::assertCount(0, $detail->selectLink('Voir les captures'));
    Assert::assertStringContainsString("$marker-journey", $this->get($owner, '/admin/capture-schedule?filters[webJourney][comparison]=%3D&filters[webJourney][value]='.$journeyId)->filter('[data-cs-grid]')->text());

    // A planned test, linked both ways.
    $testId = (int) $connection->fetchOne('SELECT id FROM web_journey_run WHERE journey_id = ? ORDER BY id DESC LIMIT 1', [$journeyId]);
    $connection->update('web_journey_run', ['schedule_id' => $schedule['id'], 'status' => 'passed'], ['id' => $testId]);
    $connection->insert('capture_schedule_run', [
      'schedule_id' => $schedule['id'], 'manual' => 'false', 'status' => 'success', 'journey_run_id' => $testId,
      'queued_at' => (new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), 'message' => 'Parcours réussi : 2 étapes',
    ]);
    Assert::assertCount(1, $this->get($owner, $path)->filter(sprintf('[data-cs-runs] a[href$="%s#run-%d"]', $journeyPath, $testId)));
    $test = $this->get($owner, $journeyPath)->filter('#run-'.$testId);
    Assert::assertStringContainsString("Planification « $marker-journey »", $test->text());
    Assert::assertCount(1, $test->filter(sprintf('a[href$="%s"]', $path)));
    $this->get($outsider, $path, 404);
    // The schedule goes with its journey, see the caller.
  }

  /** At most four runs per hour, one at a time, with their history on the detail page. */
  private function schedulesAreLimited(HttpBrowser $owner, HttpBrowser $outsider, Connection $connection, SourceGroup $group, string $marker, User $ownerAccount): void
  {
    $create = function (array $frequency, array $overrides = []) use ($owner, $group, $marker): Crawler {
      $this->get($owner, '/admin/capture-schedule/new');
      $fields = ['CaptureSchedule[name]' => $marker, 'CaptureSchedule[sourceGroup]' => (string) $group->getId(), 'CaptureSchedule[timezone]' => 'Europe/Paris'];
      foreach ($frequency as $name => $value) {
        $fields["CaptureSchedule[cronExpression][$name]"] = $value;
      }
      // The reference lists are filled by the script, so any value is allowed here.
      $form = $owner->getCrawler()->selectButton('Créer')->form()->disableValidation()->setValues($overrides + $fields);

      return $owner->submit($form);
    };
    $weekly = ['mode' => 'weekly', 'weekday' => '1', 'time' => '08:30'];
    Assert::assertStringContainsString('Les exécutions sont limitées à 4 par heure', $create(['mode' => 'custom', 'expression' => '*/10 * * * *'])->text());
    Assert::assertStringContainsString('Cette expression cron n’est pas valide', $create(['mode' => 'custom', 'expression' => 'often'])->text());
    $create($weekly);
    $schedule = $connection->fetchAssociative('SELECT id, cron_expression FROM capture_schedule WHERE name = ?', [$marker]);
    Assert::assertSame('30 8 * * 1', $schedule['cron_expression']);
    Assert::assertStringContainsString('Chaque lundi à 08:30', $this->get($owner, '/admin/capture-schedule')->filter('[data-cs-grid]')->text());

    // Dates follow the schedule's time zone, like its frequency.
    Assert::assertStringContainsString('08:30', $owner->getCrawler()->filter('[data-cs-grid] td[data-column="nextRunAt"]')->text());

    $preview = '/admin/capture-schedule/frequency/preview?timezone=Europe/Paris&mode=';
    Assert::assertCount(5, $this->get($owner, $preview.'daily&time=08:00')->filter('li'));
    Assert::assertStringContainsString('4 par heure', $this->get($owner, $preview.'custom&expression='.urlencode('*/5 * * * *'))->text());

    $path = '/admin/capture-schedule/'.$schedule['id'];
    Assert::assertStringContainsString($marker.'-owner@', $this->get($owner, $path)->filter('.cs-detail-fields')->text());
    $runNow = function () use ($owner, $path): string {
      $this->get($owner, $path);

      return $owner->submitForm('Exécuter maintenant')->text();
    };
    $addRun = static fn (string $status, string $age): int => $connection->insert('capture_schedule_run', [
      'schedule_id' => $schedule['id'], 'manual' => 'true', 'status' => $status, 'queued_at' => (new \DateTimeImmutable($age))->format('Y-m-d H:i:s'),
    ]);
    $addRun('running', '-1 minute');
    Assert::assertCount(1, $this->get($owner, $path)->filter('[data-cs-runs] [data-cs-live]'));
    Assert::assertStringContainsString('est déjà en attente ou en cours', $runNow());
    $connection->delete('capture_schedule_run', ['schedule_id' => $schedule['id']]);
    foreach (['-50 minutes', '-40 minutes', '-30 minutes', '-20 minutes'] as $age) {
      $addRun('success', $age);
    }
    Assert::assertStringContainsString('limite de 4 exécutions par heure', $runNow());
    Assert::assertSame(4, (int) $connection->fetchOne('SELECT COUNT(*) FROM capture_schedule_run WHERE schedule_id = ?', [$schedule['id']]));
    Assert::assertCount(4, $this->get($owner, $path)->filter('[data-cs-runs] li'));
    $this->get($outsider, $path, 404);
    Assert::assertSame('always', $connection->fetchOne('SELECT notify FROM capture_schedule WHERE id = ?', [$schedule['id']]));
    $this->notifiesScheduleReports($owner, $outsider, $connection, (int) $schedule['id'], $marker, $ownerAccount);
    $connection->delete('capture_schedule', ['id' => $schedule['id']]);

    // A single source, compared with a chosen capture of that source.
    $sourceId = (string) $connection->fetchOne('SELECT id FROM source WHERE source_group_id = ? ORDER BY id LIMIT 1', [$group->getId()]);
    $snapshotId = (string) $connection->fetchOne('SELECT id FROM snapshot WHERE source_id = ? ORDER BY id LIMIT 1', [$sourceId]);
    $groupSnapshotId = (string) $connection->fetchOne('SELECT id FROM source_group_snapshot WHERE source_group_id = ? ORDER BY id LIMIT 1', [$group->getId()]);
    $references = '/admin/capture-schedule/reference/options?';
    $this->get($owner, $references."target=source&id=$sourceId");
    Assert::assertContains($snapshotId, array_column(json_decode($owner->getInternalResponse()->getContent(), true), 'value'));
    $this->get($owner, $references.'target=collection&id='.$group->getId());
    Assert::assertContains($groupSnapshotId, array_column(json_decode($owner->getInternalResponse()->getContent(), true), 'value'));
    $this->get($outsider, $references."target=source&id=$sourceId", 404);
    $this->get($outsider, $references.'target=collection&id='.$group->getId(), 404);

    $single = ['CaptureSchedule[targetType]' => 'source', 'CaptureSchedule[source]' => $sourceId, 'CaptureSchedule[comparisonMode]' => 'reference'];
    Assert::assertStringContainsString('Choisissez la source à capturer', $create($weekly, ['CaptureSchedule[source]' => ''] + $single)->filter('.cs-wizard-step-target')->text());
    Assert::assertStringContainsString('Choisissez la capture de référence.', $create($weekly, $single)->filter('.cs-wizard-step-comparison')->text());
    Assert::assertStringContainsString('ne correspond pas', $create($weekly, ['CaptureSchedule[referenceSnapshot]' => '0'] + $single)->filter('.cs-wizard-step-comparison')->text());
    $create($weekly, ['CaptureSchedule[referenceSnapshot]' => $snapshotId] + $single);
    $schedule = $connection->fetchAssociative('SELECT * FROM capture_schedule WHERE name = ?', [$marker]);
    Assert::assertSame([null, $sourceId, $snapshotId], array_map(
      static fn (string $column): ?string => $schedule[$column] === null ? null : (string) $schedule[$column],
      ['source_group_id', 'source_id', 'reference_snapshot_id'],
    ));
    $path = '/admin/capture-schedule/'.$schedule['id'];
    Assert::assertCount(1, $this->get($owner, $path)->filter(sprintf('.cs-detail-fields a[href$="/admin/snapshot/%s"]', $snapshotId)));
    $edit = $this->get($owner, $path.'/edit');
    Assert::assertSame($snapshotId, $edit->filter('select[name="CaptureSchedule[referenceSnapshot]"] option[selected]')->attr('value'));
    $this->get($outsider, $path, 404);
    $connection->delete('capture_schedule', ['id' => $schedule['id']]);
  }

  /** Each run captures both sources: the schedule is only visible to who can access both. */
  private function schedulesTheComparisonOfTwoSources(HttpBrowser $owner, HttpBrowser $outsider, EntityManagerInterface $manager, Source $source, Source $otherSource, string $marker): void
  {
    $connection = $manager->getConnection();
    $create = function (string $comparedSource) use ($owner, $source, $marker): Crawler {
      $form = $this->get($owner, '/admin/capture-schedule/new')->selectButton('Créer')->form()->disableValidation()->setValues([
        'CaptureSchedule[name]' => "$marker-two", 'CaptureSchedule[timezone]' => 'Europe/Paris',
        'CaptureSchedule[cronExpression][mode]' => 'daily', 'CaptureSchedule[cronExpression][time]' => '08:00',
        'CaptureSchedule[targetType]' => 'source', 'CaptureSchedule[source]' => (string) $source->getId(),
        'CaptureSchedule[comparisonMode]' => 'source', 'CaptureSchedule[comparedSource]' => $comparedSource,
      ]);

      return $owner->submit($form);
    };
    $privateGroup = (new SourceGroup())->setName("$marker-private");
    $manager->persist($privateGroup);
    $manager->flush();
    try {
      Assert::assertStringContainsString('Choisissez la source à comparer.', $create('')->filter('.cs-wizard-step-comparison')->text());
      Assert::assertStringContainsString('Choisissez une source différente', $create((string) $source->getId())->filter('.cs-wizard-step-comparison')->text());
      $create((string) $otherSource->getId());
      $schedule = $connection->fetchAssociative('SELECT * FROM capture_schedule WHERE name = ?', ["$marker-two"]);
      Assert::assertSame(['source', $otherSource->getId()], [$schedule['comparison_mode'], (int) $schedule['compared_source_id']]);
      $path = '/admin/capture-schedule/'.$schedule['id'];
      Assert::assertCount(1, $this->get($owner, $path)->filter(sprintf('.cs-detail-fields a[href$="/admin/source/%d"]', $otherSource->getId())));
      $edit = $this->get($owner, $path.'/edit');
      Assert::assertSame((string) $otherSource->getId(), $edit->filter('select[name="CaptureSchedule[comparedSource]"] option[selected]')->attr('value'));
      $this->get($outsider, $path, 404);
      // The compared source moves to a collection the owner cannot access.
      $connection->update('source', ['source_group_id' => $privateGroup->getId()], ['id' => $otherSource->getId()]);
      $this->get($owner, $path, 404);
    } finally {
      $connection->update('source', ['source_group_id' => $source->getSourceGroup()->getId()], ['id' => $otherSource->getId()]);
      $connection->delete('capture_schedule', ['name' => "$marker-two"]);
      $connection->delete('source_group', ['id' => $privateGroup->getId()]);
    }
  }

  /** A comparison can take its second capture from another source, each list showing the captures of its source. */
  private function comparesCapturesOfTwoSources(HttpBrowser $owner, HttpBrowser $outsider, EntityManagerInterface $manager, Source $source, Snapshot $snapshot, string $marker): void
  {
    $connection = $manager->getConnection();
    $otherSource = (new Source())->setLabel("$marker-other")->setUrl('https://example.test/other');
    $source->getSourceGroup()->addSource($otherSource);
    $otherSnapshot = (new Snapshot())->setSource($otherSource)->setRawData('{"private": false}');
    $manager->persist($otherSource);
    $manager->persist($otherSnapshot);
    $manager->flush();
    $otherSourceId = (string) $otherSource->getId();
    $otherSnapshotId = (string) $otherSnapshot->getId();

    try {
      $options = '/admin/comparison/snapshot-options?id=';
      $this->get($owner, $options.$otherSourceId);
      Assert::assertSame([$otherSnapshotId], array_column(json_decode($owner->getInternalResponse()->getContent(), true), 'value'));
      $this->get($outsider, $options.$otherSourceId, 404);

      $create = function (array $values) use ($owner, $source, $snapshot, $marker): Crawler {
        $page = $this->get($owner, '/admin/comparison/new');
        Assert::assertCount(2, $page->filter('[data-compare-source] select'));
        Assert::assertCount(2, $page->filter('[data-compare-snapshot] select[data-cs-reference]'));
        // The capture lists are filled by the script, so any value is allowed here.
        $form = $page->selectButton('Créer')->form()->disableValidation()->setValues($values + [
          'Comparison[reason]' => $marker, 'Comparison[source]' => (string) $source->getId(), 'Comparison[snapshot1]' => (string) $snapshot->getId(),
        ]);

        return $owner->submit($form);
      };
      // Without a second source, the second capture must come from the first one.
      Assert::assertStringContainsString('ne correspond pas à la source choisie', $create(['Comparison[snapshot2]' => $otherSnapshotId])->text());
      $detail = $create(['Comparison[snapshot2Source]' => $otherSourceId, 'Comparison[snapshot2]' => $otherSnapshotId]);
      $comparison = $connection->fetchAssociative('SELECT * FROM comparison WHERE reason = ?', [$marker]);
      // The new comparison opens on its page, which offers to compute it.
      Assert::assertSame(self::BASE_URL.'/admin/comparison/'.$comparison['id'], $owner->getRequest()->getUri());
      Assert::assertCount(1, $detail->filter('#comparison-compute[data-cs-autoshow]'));
      Assert::assertNull($comparison['main_data']);
      $computed = $owner->submit($detail->filter('#comparison-compute form')->form());
      Assert::assertCount(0, $computed->filter('#comparison-compute'));
      Assert::assertNotNull($connection->fetchOne('SELECT main_data FROM comparison WHERE id = ?', [$comparison['id']]));
      Assert::assertSame(
        [(string) $source->getId(), (string) $snapshot->getId(), $otherSnapshotId],
        [(string) $comparison['source_id'], (string) $comparison['snapshot1_id'], (string) $comparison['snapshot2_id']],
      );
      // The AI analysis of complete captures joins them as files, each shown before sending.
      $connection->insert('ai_connector', [
        'user_id' => $source->getSourceGroup()->getOwner()->getId(), 'name' => $marker, 'provider' => 'claude',
        'model' => 'test-model', 'sealed_key' => 'not-used-here', 'enabled' => 'true',
      ]);
      $preview = $this->get($owner, '/admin/comparison/'.$comparison['id'].'/ai?mode=captures')->filter('#ai-prompt-confirmation');
      Assert::assertStringContainsString('Fichiers joints : snapshot1.json, snapshot2.json.', $preview->text());
      Assert::assertStringContainsString('Fichier joint · snapshot2.json', $preview->text());
      Assert::assertStringContainsString('{"private": false}', $preview->text());
      $this->schedulesTheComparisonOfTwoSources($owner, $outsider, $manager, $source, $otherSource, $marker);
      $edit = $this->get($owner, '/admin/comparison/'.$comparison['id'].'/edit');
      Assert::assertSame($otherSourceId, $edit->filter('select[name="Comparison[snapshot2Source]"] option[selected]')->attr('value'));
    } finally {
      $connection->delete('ai_connector', ['name' => $marker]);
      $connection->delete('comparison', ['reason' => $marker]);
      $connection->delete('snapshot', ['id' => $otherSnapshotId]);
      $connection->delete('source', ['id' => $otherSourceId]);
    }
  }

  /** Admin forms confirm what they saved, here with a tag. */
  private function savingIsConfirmed(HttpBrowser $owner, Connection $connection, string $marker): void
  {
    $label = "$marker-saved";
    try {
      $this->get($owner, '/admin/tag/new');
      $list = $owner->submitForm('Créer', ['Tag[label]' => $label]);
      Assert::assertStringContainsString("Création effectuée : Tag « $label ».", $list->filter('#flash-messages')->text());
      $id = $connection->fetchOne('SELECT id FROM tag WHERE label = ?', [$label]);
      $this->get($owner, "/admin/tag/$id/edit");
      $page = $owner->submitForm('Sauvegarder les modifications', ['Tag[description]' => 'saved']);
      Assert::assertStringContainsString("Modifications enregistrées : Tag « $label ».", $page->filter('#flash-messages')->text());
      // The message is shown once.
      Assert::assertCount(0, $this->get($owner, '/admin/tag')->filter('#flash-messages'));
    } finally {
      $connection->delete('tag', ['label' => $label]);
    }
  }

  /** The capture page holds a conversation with the AI: questions go to one of the user's connectors, the exchanges stay. */
  private function asksAiAboutCapture(HttpBrowser $owner, HttpBrowser $member, HttpBrowser $outsider, Connection $connection, Snapshot $snapshot, string $marker): void
  {
    $detailPath = '/admin/snapshot/'.$snapshot->getId();
    $askPath = $detailPath.'/ask';
    $ownerId = $snapshot->getSource()->getSourceGroup()->getOwner()->getId();
    try {
      $page = $this->get($owner, $detailPath);
      Assert::assertCount(1, $page->filter('.page-actions a[href="#ai-chat"]'));
      Assert::assertStringContainsString('Activez un connecteur', $page->filter('#ai-chat')->text());
      Assert::assertCount(0, $page->filter('#ai-chat textarea[name="question"]'));
      // A chatbot in a side panel, held to the capture and its source.
      Assert::assertCount(1, $page->filter('button[data-ai-chat-launcher][data-bs-target="#ai-chat"]'));
      Assert::assertCount(1, $page->filter('section#ai-chat.offcanvas[data-ai-chat-panel]'));
      Assert::assertStringContainsString('L’IA ne répond qu’aux questions sur cette capture et sa source.', $page->filter('#ai-chat [data-ai-chat-scope]')->text());
      $this->get($owner, $askPath);
      Assert::assertSame(self::BASE_URL.$detailPath.'#ai-chat', $owner->getRequest()->getUri());
      $this->get($outsider, $askPath, 404);

      $connection->insert('ai_connector', [
        'user_id' => $ownerId, 'name' => "$marker-ask", 'provider' => 'claude',
        'model' => 'test-model', 'sealed_key' => 'not-used-here', 'enabled' => 'true',
      ]);
      $connectorId = (string) $connection->fetchOne('SELECT id FROM ai_connector WHERE name = ?', ["$marker-ask"]);
      $chat = $this->get($owner, $detailPath)->filter('#ai-chat');
      Assert::assertCount(1, $chat->filter(sprintf('form[data-ai-chat-form] select[name="connector"] option[value="%s"]', $connectorId)));
      Assert::assertCount(0, $chat->filter('.modal'), 'The question is sent without a preview.');
      Assert::assertStringContainsString('capture.json, response.json', $chat->filter('.cs-ai-chat-notice')->text());
      // Checked before anything is sent: the question, then the connector. The question comes back in the composer.
      $page = $owner->submitForm('Envoyer', ['question' => '   ', 'connector' => $connectorId]);
      Assert::assertSame(self::BASE_URL.$detailPath.'#ai-chat', $owner->getRequest()->getUri());
      Assert::assertStringContainsString('Écrivez votre question sur la capture.', $page->filter('#flash-messages')->text());
      $form = $page->selectButton('Envoyer')->form()->disableValidation();
      $form->setValues(['question' => 'Quel est le statut ?', 'connector' => '999999999']);
      $page = $owner->submit($form);
      Assert::assertStringContainsString('Ce connecteur IA est désactivé', $page->filter('#flash-messages')->text());
      Assert::assertSame('Quel est le statut ?', $page->filter('#ai-chat textarea[name="question"]')->text());
      Assert::assertSame('', $this->get($owner, $detailPath)->filter('#ai-chat textarea[name="question"]')->text(), 'The draft is shown once.');

      foreach (["$marker question", "$marker suite"] as $question) {
        $connection->executeStatement(
          'INSERT INTO ai_snapshot_question (snapshot_id, user_id, question, provider, model, locale, markdown, created_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
          [$snapshot->getId(), $ownerId, $question, 'claude', 'test-model', 'fr', '## Réponse'],
        );
      }
      $connection->executeStatement(
        'INSERT INTO ai_snapshot_question (snapshot_id, user_id, question, in_scope, provider, model, locale, markdown, created_at)
         VALUES (?, ?, ?, false, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
        [$snapshot->getId(), $ownerId, "$marker hors sujet", 'claude', 'test-model', 'fr', 'Je ne peux répondre qu’aux questions sur cette capture et sa source'],
      );
      // A question refused as outside the capture and its source is marked.
      $refused = $this->get($owner, $detailPath)->filter('#ai-chat .cs-ai-chat-turn.is-out-of-scope');
      Assert::assertCount(1, $refused);
      Assert::assertSame('Hors périmètre', $refused->filter('[data-ai-out-of-scope]')->text());
      $connection->executeStatement('DELETE FROM ai_snapshot_question WHERE question = ?', ["$marker hors sujet"]);
      // Oldest first, like a conversation, for every user who can see the capture.
      $memberChat = $this->get($member, $detailPath)->filter('#ai-chat');
      Assert::assertSame(["$marker question", "$marker suite"], $memberChat->filter('.cs-ai-chat-question')->each(static fn (Crawler $bubble): string => $bubble->text()));
      Assert::assertCount(0, $memberChat->filter('form[action*="/delete"]'));
      $chat = $this->get($owner, $detailPath)->filter('#ai-chat');
      Assert::assertSame('Réponse', $chat->filter('.cs-ai-chat-msg-ai .cs-ai-markdown-rendered h2')->first()->text());
      Assert::assertSame('Vous', trim(explode('·', $chat->filter('.cs-ai-chat-msg-user .cs-ai-chat-meta')->first()->text())[0]));
      $page = $owner->submit($chat->filter('form[action*="/delete"]')->first()->form());
      Assert::assertStringContainsString('Question supprimée de l’historique.', $page->filter('#flash-messages')->text());
      Assert::assertSame(["$marker suite"], $page->filter('#ai-chat .cs-ai-chat-question')->each(static fn (Crawler $bubble): string => $bubble->text()));
    } finally {
      $connection->executeStatement('DELETE FROM ai_snapshot_question WHERE question LIKE ?', ["$marker %"]);
      $connection->delete('ai_connector', ['name' => "$marker-ask"]);
    }
  }

  private function asksAiAboutComparison(HttpBrowser $owner, HttpBrowser $member, HttpBrowser $outsider, Connection $connection, Comparison $comparison, string $marker): void
  {
    $detailPath = '/admin/comparison/'.$comparison->getId();
    $askPath = $detailPath.'/ask';
    $ownerId = $comparison->getSource()->getSourceGroup()->getOwner()->getId();
    try {
      $page = $this->get($owner, $detailPath);
      Assert::assertCount(1, $page->filter('.page-actions a[href="#ai-chat"]'));
      Assert::assertStringContainsString('Activez un connecteur', $page->filter('#ai-chat')->text());
      // The scope is stated to the user.
      Assert::assertStringContainsString('L’IA ne répond qu’aux questions sur cette comparaison', $page->filter('#ai-chat [data-ai-chat-scope]')->text());
      // A chatbot: a floating button opens the conversation in a side panel.
      Assert::assertCount(1, $page->filter('button[data-ai-chat-launcher][data-bs-toggle="offcanvas"][data-bs-target="#ai-chat"]'));
      Assert::assertCount(1, $page->filter('section#ai-chat.offcanvas.offcanvas-end[data-ai-chat-panel] button[data-bs-dismiss="offcanvas"]'));
      Assert::assertCount(1, $page->filter('[data-ai-chat-expanded] [data-ai-chat-expanded-body]'));
      $this->get($owner, $askPath);
      Assert::assertSame(self::BASE_URL.$detailPath.'#ai-chat', $owner->getRequest()->getUri());
      $this->get($outsider, $askPath, 404);
      $outsider->request('POST', self::BASE_URL.$askPath, ['question' => 'x', 'connector' => '1']);
      Assert::assertSame(404, $outsider->getResponse()->getStatusCode());

      $connection->insert('ai_connector', [
        'user_id' => $ownerId, 'name' => "$marker-compare", 'provider' => 'claude',
        'model' => 'test-model', 'sealed_key' => 'not-used-here', 'enabled' => 'true',
      ]);
      $connectorId = (string) $connection->fetchOne('SELECT id FROM ai_connector WHERE name = ?', ["$marker-compare"]);
      $chat = $this->get($owner, $detailPath)->filter('#ai-chat');
      $form = $chat->filter('form[data-ai-chat-form]');
      Assert::assertCount(1, $form->filter(sprintf('select[name="connector"] option[value="%s"]', $connectorId)));
      Assert::assertStringEndsWith($askPath, $form->attr('action'));
      Assert::assertStringContainsString('snapshot1', $chat->filter('.cs-ai-chat-notice')->text());
      Assert::assertStringContainsString('snapshot2', $chat->filter('.cs-ai-chat-notice')->text());
      // Checked before anything is sent, with the question kept in the composer.
      $page = $owner->submit($form->form()->disableValidation(), ['question' => '   ', 'connector' => $connectorId]);
      Assert::assertStringContainsString('Écrivez votre question sur la comparaison.', $page->filter('#flash-messages')->text());
      $page = $owner->submit($page->filter('#ai-chat form[data-ai-chat-form]')->form()->disableValidation(), ['question' => 'Quels champs ont changé ?', 'connector' => '999999999']);
      Assert::assertStringContainsString('Ce connecteur IA est désactivé', $page->filter('#flash-messages')->text());
      Assert::assertSame('Quels champs ont changé ?', $page->filter('#ai-chat textarea[name="question"]')->text());
      // Another user's connector cannot be used.
      $member->request('POST', self::BASE_URL.$askPath, ['question' => 'x', 'connector' => $connectorId, '_token' => 'invalid']);
      Assert::assertSame(403, $member->getResponse()->getStatusCode());

      foreach ([["$marker dans le périmètre", true, '## Réponse'], ["$marker hors périmètre", false, 'Je ne peux répondre qu’aux questions sur cette comparaison']] as [$question, $inScope, $markdown]) {
        $connection->executeStatement(
          'INSERT INTO ai_comparison_question (comparison_id, user_id, question, in_scope, provider, model, locale, markdown, created_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
          [$comparison->getId(), $ownerId, $question, $inScope ? 'true' : 'false', 'claude', 'test-model', 'fr', $markdown],
        );
      }
      // Oldest first for everyone who can see the comparison; a refused question is marked.
      $memberChat = $this->get($member, $detailPath)->filter('#ai-chat');
      Assert::assertSame(["$marker dans le périmètre", "$marker hors périmètre"], $memberChat->filter('.cs-ai-chat-question')->each(static fn (Crawler $bubble): string => $bubble->text()));
      Assert::assertCount(1, $memberChat->filter('.cs-ai-chat-turn.is-out-of-scope [data-ai-out-of-scope]'));
      // Every answer can be enlarged; the launcher counts the exchanges.
      Assert::assertCount(2, $memberChat->filter('.cs-ai-chat-turn [data-ai-chat-expand]'));
      Assert::assertStringStartsWith('2', trim($this->get($member, $detailPath)->filter('[data-ai-chat-launcher] .cs-ai-chat-launcher-count')->text()));
      Assert::assertCount(0, $memberChat->filter('form[action*="/delete"]'));
      $chat = $this->get($owner, $detailPath)->filter('#ai-chat');
      $page = $owner->submit($chat->filter('form[action*="/ask/"][action$="/delete"]')->last()->form());
      Assert::assertStringContainsString('Question supprimée de l’historique.', $page->filter('#flash-messages')->text());
      Assert::assertSame(["$marker dans le périmètre"], $page->filter('#ai-chat .cs-ai-chat-question')->each(static fn (Crawler $bubble): string => $bubble->text()));
    } finally {
      $connection->executeStatement('DELETE FROM ai_comparison_question WHERE question LIKE ?', ["$marker %"]);
      $connection->delete('ai_connector', ['name' => "$marker-compare"]);
    }
  }

  private function notifiesScheduleReports(HttpBrowser $owner, HttpBrowser $outsider, Connection $connection, int $scheduleId, string $marker, User $ownerAccount): void
  {
    $notifications = new NotificationRepository($connection);
    $ownerId = (int) $ownerAccount->getId();
    try {
      // The report of a finished run reaches the owner as the schedule asks.
      $schedule = (new CaptureSchedule())->setName("$marker-memory")->setOwner($ownerAccount);
      $notifier = new ScheduleRunNotifier($notifications, new NullLogger());
      $runWith = static function (string $status) use ($schedule): CaptureScheduleRun {
        $run = new CaptureScheduleRun($schedule, false, new \DateTimeImmutable());
        $run->finish($status, "1 capture\nUne source a échoué", new \DateTimeImmutable());

        return $run;
      };
      Assert::assertTrue($notifier->notify($runWith(CaptureSchedule::STATUS_SUCCESS)));
      $schedule->setNotify(CaptureSchedule::NOTIFY_PROBLEMS);
      Assert::assertFalse($notifier->notify($runWith(CaptureSchedule::STATUS_SUCCESS)));
      Assert::assertTrue($notifier->notify($runWith(CaptureSchedule::STATUS_PARTIAL)));
      $schedule->setNotify(CaptureSchedule::NOTIFY_NEVER);
      Assert::assertFalse($notifier->notify($runWith(CaptureSchedule::STATUS_FAILED)));
      Assert::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification WHERE user_id = ? AND subject = ?', [$ownerId, "$marker-memory"]));
      $connection->delete('notification', ['subject' => "$marker-memory"]);

      $runId = (int) $connection->fetchOne('SELECT id FROM capture_schedule_run WHERE schedule_id = ? ORDER BY id LIMIT 1', [$scheduleId]);
      $id = $notifications->add($ownerId, NotificationRepository::TYPE_SCHEDULE_RUN, $marker, 'partial', "3 captures\nUne source a échoué", $scheduleId, $runId);
      $notifications->add($ownerId, NotificationRepository::TYPE_SCHEDULE_RUN, "$marker-old", 'success', '2 captures');

      // The bell counts the unread notifications and shows the latest ones.
      $bell = $this->get($owner, '/admin')->filter('[data-cs-notifications]')->first();
      $unread = $notifications->countUnread($ownerId);
      Assert::assertGreaterThanOrEqual(2, $unread);
      Assert::assertSame((string) min($unread, 99), trim($bell->filter('[data-cs-notifications-count]')->text()));
      Assert::assertStringContainsString("Rapport de la planification « $marker »", $bell->filter('.cs-notifications-list')->text());
      $this->get($owner, '/admin/notifications/summary');
      Assert::assertSame(['unread' => $unread], json_decode($owner->getInternalResponse()->getContent(), true));
      // Nobody else sees them.
      Assert::assertStringNotContainsString("planification « $marker", $this->get($outsider, '/admin/notifications')->text());
      Assert::assertCount(0, $outsider->getCrawler()->filter('.cs-notification'));
      $outsider->request('POST', self::BASE_URL."/admin/notifications/$id/delete");
      Assert::assertSame(403, $outsider->getResponse()->getStatusCode());

      // The page lists the report with its summary; opening it marks it read and leads to the run.
      $page = $this->get($owner, '/admin/notifications');
      $item = $page->filter("#notification-$id");
      Assert::assertStringContainsString('is-unread', (string) $item->attr('class'));
      Assert::assertSame('3 captures', $item->filter('.cs-notification-summary')->text());
      Assert::assertSame(['Une source a échoué'], $item->filter('.cs-runs-errors li')->each(static fn (Crawler $line): string => $line->text()));
      Assert::assertCount(1, $item->filter('.cs-notification-head .badge-warning'));
      $owner->submit($item->filter('form[action$="/open"]')->form());
      Assert::assertStringEndsWith("/admin/capture-schedule/$scheduleId#run-$runId", $owner->getRequest()->getUri());
      Assert::assertNotNull($connection->fetchOne('SELECT read_at FROM notification WHERE id = ?', [$id]));
      Assert::assertCount(1, $owner->getCrawler()->filter("#run-$runId"));

      // Marked unread again, then all read; deletions go through a confirmation modal.
      $page = $owner->submit($this->get($owner, '/admin/notifications')->filter("#notification-$id form[action$=\"/read\"]")->form());
      Assert::assertCount(1, $page->filter("#notification-$id.is-unread"));
      $page = $owner->submit($page->filter('form[action$="/read-all"]')->form());
      Assert::assertSame(0, $notifications->countUnread($ownerId));
      Assert::assertCount(0, $page->filter('.cs-notification.is-unread'));
      Assert::assertCount(1, $page->filter("#cs-notification-delete-$id.modal form[action$=\"/$id/delete\"]"));
      $page = $owner->submit($page->filter("#cs-notification-delete-$id form")->form());
      Assert::assertStringContainsString('Notification supprimée.', $page->filter('#flash-messages')->text());
      Assert::assertCount(0, $page->filter("#notification-$id"));
      $page = $owner->submit($page->filter('#cs-notifications-delete-read form')->form());
      Assert::assertSame(0, $notifications->count($ownerId));
      Assert::assertStringContainsString('Aucune notification pour le moment.', $page->text());
    } finally {
      $connection->delete('notification', ['user_id' => $ownerId]);
    }
  }

  /** The API and the MCP server see what the admin shows the token's user, and nothing of a source's secrets. */
  private function apiAndMcpReachOnlyTheUsersData(HttpBrowser $owner, HttpBrowser $outsider, Connection $connection, Source $source, Snapshot $snapshot, User $outsiderAccount): void
  {
    $http = HttpClient::create();
    $call = static function (string $method, string $path, ?string $token, mixed $json = null, array $headers = []) use ($http): array {
      $options = ['headers' => $headers + ($token === null ? [] : ['Authorization' => "Bearer $token"])];
      if ($json !== null) {
        $options['body'] = is_string($json) ? $json : json_encode($json);
        $options['headers']['Content-Type'] = 'application/json';
      }
      $response = $http->request($method, self::BASE_URL.$path, $options);
      $content = $response->getContent(false);

      return [$response->getStatusCode(), $content === '' ? null : json_decode($content, true), $response->getHeaders(false)];
    };
    $mcp = static function (?string $token, string $method, array $params = []) use ($call): array {
      return $call('POST', '/mcp', $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    };

    try {
      // A token is created in the admin and shown once.
      $this->get($owner, '/admin/api-tokens');
      $page = $owner->submitForm('Créer le jeton', ['name' => 'Acceptance', 'lifetime' => '30']);
      $token = $page->filter('[data-cs-api-token-value]')->attr('value');
      Assert::assertMatchesRegularExpression('/^cs_[0-9a-f]{48}$/', (string) $token);
      Assert::assertCount(0, $this->get($owner, '/admin/api-tokens')->filter('[data-cs-api-token-value]'));
      Assert::assertStringContainsString(substr($token, 0, 9).'…', $owner->getCrawler()->filter('.cs-api-token-table')->text());
      Assert::assertSame(64, strlen((string) $connection->fetchOne('SELECT token_hash FROM api_token WHERE token_hint = ?', [substr($token, 0, 9)])));
      Assert::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM api_token WHERE token_hash = ?', [$token]));
      $outsiderToken = (new ApiTokenRepository($connection))->create((int) $outsiderAccount->getId(), 'Outsider', 30)['token'];

      // Without a valid token, nothing.
      [$status, $body, $headers] = $call('GET', '/api/v1/me', null);
      Assert::assertSame([401, 'unauthorized'], [$status, $body['error']['code']]);
      Assert::assertSame('Bearer realm="cheqGaps"', $headers['www-authenticate'][0]);
      Assert::assertSame(401, $call('GET', '/api/v1/me', 'cs_'.str_repeat('0', 48))[0]);
      Assert::assertSame(401, $call('GET', '/api/v1/me', null, null, ['Cookie' => implode('; ', array_map(
        static fn ($cookie): string => $cookie->getName().'='.$cookie->getValue(),
        $owner->getCookieJar()->all(),
      ))])[0], 'The session of the admin does not open the API.');
      Assert::assertSame(401, $mcp(null, 'tools/list')[0]);

      [$status, $body] = $call('GET', '/api/v1/me', $token);
      Assert::assertSame([200, $snapshot->getSource()->getSourceGroup()->getOwner()->getUserIdentifier()], [$status, $body['email']]);
      [, $body] = $call('GET', '/api/v1/sources?collection_id='.$source->getSourceGroup()->getId(), $token);
      Assert::assertSame(1, $body['meta']['total']);
      Assert::assertSame($source->getLabel(), $body['data'][0]['label']);
      Assert::assertSame([], array_intersect(['headers', 'cookies', 'query', 'body', 'options'], array_keys($body['data'][0])));
      [, $body] = $call('GET', '/api/v1/captures/'.$snapshot->getId().'?max_length=5&offset=1', $token, null, ['Accept-Language' => 'en']);
      Assert::assertSame(['"priv', true, 17], [$body['data']['content'], $body['data']['content_truncated'], $body['data']['content_length']]);
      Assert::assertSame('invalid_parameter', $call('GET', '/api/v1/captures?per_page=101', $token)[1]['error']['code']);

      // Another user reaches none of it.
      Assert::assertSame(404, $call('GET', '/api/v1/sources/'.$source->getId(), $outsiderToken)[0]);
      Assert::assertSame(404, $call('GET', '/api/v1/captures/'.$snapshot->getId(), $outsiderToken)[0]);
      Assert::assertNotContains($source->getId(), array_column($call('GET', '/api/v1/sources?per_page=100', $outsiderToken)[1]['data'], 'id'));
      Assert::assertSame(404, $call('POST', '/api/v1/sources/'.$source->getId().'/capture', $outsiderToken)[0]);
      Assert::assertSame(404, $call('POST', '/api/v1/comparisons', $outsiderToken, ['capture1_id' => $snapshot->getId(), 'capture2_id' => $snapshot->getId()])[0]);

      // Actions use the builders of the admin.
      [$status, $body] = $call('POST', '/api/v1/sources/'.$source->getId().'/capture', $token);
      Assert::assertSame('capture_failed', $body['error']['code'], (string) $status);
      Assert::assertStringContainsString('Impossible d’interroger la source', implode(' ', $body['error']['details']));
      [$status, $body] = $call('POST', '/api/v1/comparisons', $token, ['capture1_id' => $snapshot->getId(), 'capture2_id' => $snapshot->getId(), 'reason' => 'Acceptance']);
      Assert::assertSame([201, false, $snapshot->getId()], [$status, $body['data']['changed'], $body['data']['capture1_id']]);
      Assert::assertSame('invalid_json', $call('POST', '/api/v1/comparisons', $token, '{')[1]['error']['code']);
      Assert::assertSame(['page' => 1, 'per_page' => 25, 'total' => 0, 'unread' => 0], $call('GET', '/api/v1/notifications', $token)[1]['meta']);

      // The MCP server offers the same reads and actions as tools.
      [$status, $body] = $mcp($token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'acceptance', 'version' => '1']]);
      Assert::assertSame([200, '2025-06-18', 'cheqgaps'], [$status, $body['result']['protocolVersion'], $body['result']['serverInfo']['name']]);
      Assert::assertSame(202, $call('POST', '/mcp', $token, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])[0]);
      $tools = array_column($mcp($token, 'tools/list')[1]['result']['tools'], null, 'name');
      Assert::assertCount(32, $tools);
      Assert::assertTrue($tools['get_run']['annotations']['readOnlyHint']);
      Assert::assertTrue($tools['get_capture']['annotations']['readOnlyHint']);
      Assert::assertFalse($tools['capture_source']['annotations']['readOnlyHint']);
      $result = $mcp($token, 'tools/call', ['name' => 'get_capture', 'arguments' => ['capture_id' => $snapshot->getId()]])[1]['result'];
      Assert::assertSame([false, '{"private": true}'], [$result['isError'], $result['structuredContent']['content']]);
      Assert::assertSame($result['structuredContent'], json_decode($result['content'][0]['text'], true));
      $result = $mcp($outsiderToken, 'tools/call', ['name' => 'get_capture', 'arguments' => ['capture_id' => $snapshot->getId()]])[1]['result'];
      Assert::assertSame([true, 'not_found'], [$result['isError'], $result['structuredContent']['error']['code']]);
      Assert::assertSame(-32602, $mcp($token, 'tools/call', ['name' => 'drop_database'])[1]['error']['code']);
      Assert::assertSame(403, $call('POST', '/mcp', $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'https://elsewhere.example'])[0]);
      Assert::assertSame(405, $call('GET', '/mcp', $token)[0]);

      // An expired or revoked token no longer opens anything.
      $connection->executeStatement("UPDATE api_token SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 minute' WHERE user_id = ?", [$outsiderAccount->getId()]);
      Assert::assertSame(401, $call('GET', '/api/v1/me', $outsiderToken)[0]);
      $page = $this->get($owner, '/admin/api-tokens');
      Assert::assertCount(1, $page->filter('.modal form[action$="/revoke"]'));
      $page = $owner->submit($page->filter('.modal form[action$="/revoke"]')->form());
      Assert::assertStringContainsString('Jeton révoqué.', $page->filter('#flash-messages')->text());
      Assert::assertSame(401, $call('GET', '/api/v1/me', $token)[0]);
    } finally {
      $connection->executeStatement("DELETE FROM comparison WHERE source_id = ? AND reason LIKE 'Acceptance : %'", [$source->getId()]);
      $connection->executeStatement('DELETE FROM api_token WHERE user_id IN (?, ?)', [$snapshot->getSource()->getSourceGroup()->getOwner()->getId(), $outsiderAccount->getId()]);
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
