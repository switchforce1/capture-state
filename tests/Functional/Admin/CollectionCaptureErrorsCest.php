<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Environment;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupSnapshot;
use App\Entity\User;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * "Capture the sources" of a capture collection skips a source that cannot be
 * captured, such as one whose URL uses an empty variable, and says so instead
 * of failing the whole page.
 */
final class CollectionCaptureErrorsCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'capture-state-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
  private SourceGroup $group;
  private Environment $environment;
  private SourceGroupSnapshot $groupSnapshot;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'capture-errors-'.bin2hex(random_bytes(6));
    $this->user = new User("$marker@example.test");
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->environment = (new Environment())->setName($marker)->setOwner($this->user)->setVariables(['baseUrl' => '']);
    $this->group = (new SourceGroup())->setName("$marker-collection");
    $this->group->setOwner($this->user);
    $this->group->setDefaultEnvironment($this->environment);
    $this->group->addSource((new Source())->setLabel("$marker-health")->setUrl('{{baseUrl}}/health'));
    $this->groupSnapshot = (new SourceGroupSnapshot())->setName("$marker-captures")->setCode($marker)->setSourceGroup($this->group);
    foreach ([$this->user, $this->environment, $this->group, ...$this->group->getSources(), $this->groupSnapshot] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
  }

  public function _after(): void
  {
    $this->connection->executeStatement('DELETE FROM snapshot WHERE source_group_snapshot_id = ?', [$this->groupSnapshot->getId()]);
    $this->connection->delete('source_group_snapshot', ['id' => $this->groupSnapshot->getId()]);
    $this->connection->executeStatement('DELETE FROM source WHERE source_group_id = ?', [$this->group->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->delete('environment', ['id' => $this->environment->getId()]);
    $this->connection->delete('app_user', ['id' => $this->user->getId()]);
    $this->kernel->shutdown();
  }

  public function reportsTheSourcesThatFail(FunctionalTester $I): void
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $this->user->getUserIdentifier(), '_password' => self::PASSWORD]);
    // The list of capture collections, filtered on the collection, holds the button.
    $page = $client->request('GET', self::BASE_URL.'/admin/source-group-snapshot?'.http_build_query(['filters' => ['sourceGroup' => ['comparison' => '=', 'value' => $this->group->getId()]]]));
    $form = $page->filter('form[action*="/'.$this->groupSnapshot->getId().'/create-snapshots"]');
    Assert::assertCount(1, $form);

    $client->request('POST', $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value')]);

    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    $content = $client->getResponse()->getContent();
    Assert::assertStringContainsString('Aucune capture créée ; 1 source en échec', $content);
    Assert::assertStringContainsString('health', $content);
  }
}
