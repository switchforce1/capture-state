<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Ai\AiComparison;
use App\Ai\AiProvider;
use App\Ai\AiSchedulePlanner;
use App\Entity\CaptureSchedule;
use App\Entity\Environment;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Factory\PlannedScheduleFactory;
use App\Kernel;
use App\Repository\AiConnectorRepository;
use App\Repository\EnvironmentRepository;
use App\Repository\NotificationChannelRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * A schedule prepared by the AI from a request in plain language: the request page, the wizard
 * filled by a draft without anything saved, and the source it can offer to create. The AI call
 * and the closed schema of its answer are covered by AiSchedulePlannerCest.
 */
final class SchedulePlanCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'capture-state-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
  private User $outsider;
  private SourceGroup $group;
  private Source $source;
  private Environment $environment;
  private Environment $foreign;
  private int $channel;
  private int $foreignChannel;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'plan-'.bin2hex(random_bytes(6));
    $this->user = new User("$marker@example.test");
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->outsider = new User("$marker-outsider@example.test");
    $this->outsider->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->group = (new SourceGroup())->setName("$marker-collection");
    $this->group->setOwner($this->user);
    $this->source = (new Source())->setLabel("$marker-products")->setUrl('https://example.test/products');
    $this->group->addSource($this->source);
    $this->environment = (new Environment())->setName("$marker-recette")->setOwner($this->user);
    $this->foreign = (new Environment())->setName("$marker-foreign")->setOwner($this->outsider);
    foreach ([$this->user, $this->outsider, $this->group, $this->source, $this->environment, $this->foreign] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
    $channels = new NotificationChannelRepository($this->connection);
    $this->channel = $channels->create((int) $this->user->getId(), 'Équipe', 'slack', 'sealed', 'hooks.slack.com', null, 'none', null, 'fr');
    $this->foreignChannel = $channels->create((int) $this->outsider->getId(), 'Autre', 'slack', 'sealed', 'hooks.slack.com', null, 'none', null, 'fr');
  }

  public function _after(): void
  {
    $this->connection->executeStatement('DELETE FROM capture_schedule WHERE owner_id IN (?, ?)', [$this->user->getId(), $this->outsider->getId()]);
    $this->connection->executeStatement('DELETE FROM source WHERE source_group_id = ? OR label LIKE ?', [$this->group->getId(), 'plan-%-created']);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM environment WHERE id IN (?, ?)', [$this->environment->getId(), $this->foreign->getId()]);
    $this->connection->executeStatement('DELETE FROM notification_channel WHERE user_id IN (?, ?)', [$this->user->getId(), $this->outsider->getId()]);
    $this->connection->executeStatement('DELETE FROM ai_connector WHERE user_id = ?', [$this->user->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$this->user->getId(), $this->outsider->getId()]);
    $this->kernel->shutdown();
  }

  public function fillsTheScheduleWithOnlyWhatTheUserCanChoose(FunctionalTester $I): void
  {
    $factory = new PlannedScheduleFactory($this->manager, new EnvironmentRepository($this->kernel->getContainer()->get('doctrine')), new NotificationChannelRepository($this->connection));
    $schedule = $factory->apply((new CaptureSchedule())->setOwner($this->user), [
      'name' => 'Prix des produits',
      'target_type' => CaptureSchedule::TARGET_SOURCE,
      'target_id' => $this->source->getId(),
      'environment_id' => $this->foreign->getId(),
      'cron' => '0 8 * * *',
      'timezone' => 'Europe/Paris',
      'compare' => CaptureSchedule::COMPARE_PREVIOUS,
      'notify' => CaptureSchedule::NOTIFY_PROBLEMS,
      'channel_ids' => [$this->channel, $this->foreignChannel],
      'checks' => [['kind' => 'path', 'target' => 'content', 'path' => 'items[*].price', 'operator' => 'gte', 'value' => '0.01', 'connector' => null]],
    ], $this->user);

    Assert::assertSame('Prix des produits', $schedule->getName());
    Assert::assertSame($this->source, $schedule->getSource());
    Assert::assertNull($schedule->getEnvironment(), 'Another user’s environment is never set.');
    Assert::assertSame([$this->channel], $schedule->getChannelIds(), 'Only the user’s own channels.');
    Assert::assertSame('0 8 * * *', $schedule->getCronExpression());
    Assert::assertSame(CaptureSchedule::NOTIFY_PROBLEMS, $schedule->getNotify());
    Assert::assertCount(1, $schedule->getChecks());
    Assert::assertNull($schedule->getId(), 'Nothing is saved.');
  }

  public function offersEverySourceTheUserCanCapture(FunctionalTester $I): void
  {
    // A web page is captured like HTML by a schedule: the AI must be able to target it.
    $page = (new Source())->setLabel($this->source->getLabel().'-page')->setUrl('https://example.test/page')->setTypeCode('WEB_PAGE');
    $this->group->addSource($page);
    $this->manager->persist($page);
    $this->manager->flush();

    // The inventory never calls the AI.
    $ai = (new \ReflectionClass(AiComparison::class))->newInstanceWithoutConstructor();
    $planner = new AiSchedulePlanner($ai, $this->manager, new EnvironmentRepository($this->kernel->getContainer()->get('doctrine')), new NotificationChannelRepository($this->connection));
    $sources = $planner->inventory($this->user)['sources'];
    Assert::assertArrayHasKey($this->source->getId(), $sources);
    Assert::assertSame('WEB_PAGE', $sources[$page->getId()]['type'] ?? null);
  }

  public function theRequestPageIsGuarded(FunctionalTester $I): void
  {
    $client = $this->login($this->user);
    $index = $client->request('GET', self::BASE_URL.'/admin/capture-schedule');
    $link = $index->filter('a[href$="/admin/capture-schedule/plan"]');
    Assert::assertCount(1, $link);

    // Without an AI connector: a link to add one, no form.
    $page = $client->click($link->link());
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    Assert::assertStringContainsString('Ajoutez un connecteur', $page->filter('.cs-empty')->text());
    Assert::assertCount(0, $page->filter('form.cs-schedule-plan-form'));

    (new AiConnectorRepository($this->connection))->save($this->user, 0, 'Test', AiProvider::OpenAI, 'model', 'sealed', true, false);
    $page = $client->request('GET', self::BASE_URL.'/admin/capture-schedule/plan');
    $form = $page->filter('form.cs-schedule-plan-form');
    Assert::assertCount(1, $form);

    // An empty request goes nowhere, and comes back to the page; a forged token is refused.
    $client->request('POST', self::BASE_URL.'/admin/capture-schedule/plan', [
      '_token' => $form->filter('input[name="_token"]')->attr('value'), 'request' => '   ', 'connector' => '0',
    ]);
    Assert::assertStringContainsString('Décrivez la surveillance à préparer.', $client->getResponse()->getContent());
    $client->request('POST', self::BASE_URL.'/admin/capture-schedule/plan', ['_token' => 'forged', 'request' => 'Surveille', 'connector' => '1']);
    Assert::assertContains($client->getResponse()->getStatusCode(), [403, 422]);

    // A draft that is not in the session changes nothing; no schedule was saved.
    $new = $client->request('GET', self::BASE_URL.'/admin/capture-schedule/new?plan=0123456789abcdef');
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    Assert::assertCount(0, $new->filter('.cs-schedule-plan'));
    Assert::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM capture_schedule WHERE owner_id = ?', [$this->user->getId()]));
  }

  public function theSourceToCreateIsOnlyPrefilled(FunctionalTester $I): void
  {
    $client = $this->login($this->user);
    $page = $client->request('GET', self::BASE_URL.'/admin/source/new?'.http_build_query(['label' => 'Stocks', 'url' => 'https://api.example.test/stocks', 'type' => 'XML_URL']));
    Assert::assertSame('Stocks', $page->filter('input[name="Source[label]"]')->attr('value'));
    Assert::assertSame('https://api.example.test/stocks', $page->filter('[name="Source[url]"]')->attr('value'));

    // Only an http(s) address.
    $page = $client->request('GET', self::BASE_URL.'/admin/source/new?'.http_build_query(['url' => 'file:///etc/passwd']));
    Assert::assertNotSame('file:///etc/passwd', $page->filter('[name="Source[url]"]')->attr('value'));
  }

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
