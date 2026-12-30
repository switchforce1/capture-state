<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Http\CaptureHttpClient;
use App\Kernel;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * A source never reads the internal network, through the application itself: capturing it
 * and testing its endpoint are both refused with a translated message, and nothing is recorded.
 */
final class CaptureNetworkCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'cheqgaps-test-password';

  public function capturesNeverReachTheInternalNetwork(FunctionalTester $I): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $kernel = new Kernel($_SERVER['APP_ENV'], false);
    $kernel->boot();
    $manager = $kernel->getContainer()->get('doctrine')->getManager();
    $connection = $manager->getConnection();
    $marker = 'capture-network-'.bin2hex(random_bytes(6));

    $user = new User("$marker@example.test");
    $user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $group = (new SourceGroup())->setName($marker);
    $group->setOwner($user);
    $targets = [
      // The cloud metadata, the database and the application itself, by IP or by name.
      'http://169.254.169.254/latest/meta-data/' => '169.254.169.254',
      'http://db:5432/' => 'db',
      'http://localhost/admin' => 'localhost',
      'http://127.0.0.1:8099/' => '127.0.0.1',
    ];
    $sources = [];
    foreach (array_keys($targets) as $url) {
      $source = (new Source())->setLabel("$marker ".$url)->setUrl($url);
      $group->addSource($source);
      $sources[$url] = $source;
    }
    $manager->persist($user);
    $manager->persist($group);
    foreach ($sources as $source) {
      $manager->persist($source);
    }
    $manager->flush();

    try {
      $client = new HttpBrowser(HttpClient::create());
      $client->request('GET', self::BASE_URL.'/login');
      $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);
      Assert::assertSame(self::BASE_URL.'/admin', $client->getRequest()->getUri());

      foreach ($sources as $url => $source) {
        $refusal = sprintf('l’adresse « %s » appartient au réseau interne', $targets[$url]);

        // Testing the endpoint, in the modal of the edit page.
        $editPage = $client->request('GET', self::BASE_URL.'/admin/source/'.$source->getUuid().'/edit');
        $testButton = $editPage->filter(sprintf('form[action$="/admin/source/%s/test-endpoint"] button[data-cs-source-test]:not([form])', $source->getUuid()));
        $preview = $client->submit($testButton->form(), [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        Assert::assertSame(200, $client->getResponse()->getStatusCode(), $url);
        Assert::assertStringContainsString($refusal, $preview->filter('.alert-danger')->text(), $url);
        Assert::assertCount(0, $preview->filter('.snapshot-http'), $url);

        // Capturing it from the list of sources.
        $index = $client->request('GET', self::BASE_URL.'/admin/source');
        $capture = $index->filter(sprintf('form[method="post"][action$="/admin/source/%s/create-snapshot"]', $source->getUuid()));
        $page = $client->submit($capture->form());
        Assert::assertStringContainsString($refusal, $page->filter('.alert-danger')->text(), $url);
      }

      // The same refusal in English.
      $client->request('GET', self::BASE_URL.'/admin?_locale=en');
      $source = $sources['http://169.254.169.254/latest/meta-data/'];
      $editPage = $client->request('GET', self::BASE_URL.'/admin/source/'.$source->getUuid().'/edit');
      $preview = $client->submit($editPage->filter('form[action$="/test-endpoint"] button[data-cs-source-test]:not([form])')->form());
      Assert::assertStringContainsString('the address “169.254.169.254” belongs to the internal network', $preview->filter('.alert-danger')->text());

      Assert::assertSame(0, (int) $connection->fetchOne(
        'SELECT COUNT(*) FROM snapshot WHERE source_id IN (SELECT id FROM source WHERE source_group_id = ?)',
        [$group->getId()],
      ));
    } finally {
      $connection->delete('source', ['source_group_id' => $group->getId()]);
      $connection->delete('source_group', ['id' => $group->getId()]);
      $connection->delete('app_user', ['id' => $user->getId()]);
      $kernel->shutdown();
    }
  }

  public function allowedHostsOpenTheInternalNetworkInLocal(FunctionalTester $I): void
  {
    // The real client of the application, allowed to reach nginx: the request goes through.
    $client = new CaptureHttpClient(HttpClient::create(), 'nginx');
    $I->assertSame(200, $client->request('GET', self::BASE_URL.'/login')->getStatusCode());

    // Without it, nginx is refused, after the DNS resolution of its name.
    $client = new CaptureHttpClient(HttpClient::create());
    try {
      $client->request('GET', self::BASE_URL.'/login')->getStatusCode();
      $I->fail('nginx should be refused.');
    } catch (\Throwable $exception) {
      $I->assertSame(['host' => 'nginx', 'url' => self::BASE_URL.'/login'], CaptureHttpClient::blockedTarget($exception));
    }
  }
}
