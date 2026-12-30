<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Ai\AiProvider;
use App\Check\CheckRule;
use App\Entity\CaptureSchedule;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Kernel;
use App\Repository\AiConnectorRepository;
use App\Repository\CaptureScheduleRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * Verifications suggested by the AI on a capture: the page, the schedules they can go to,
 * and their addition, which never trusts rules posted by the browser. The AI call itself is
 * covered by AiCheckSuggesterCest.
 */
final class CheckSuggestionsCest
{
  private const BASE_URL = 'http://nginx';
  private const PASSWORD = 'cheqgaps-test-password';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
  private User $outsider;
  private SourceGroup $group;
  private Source $source;
  private Source $other;
  private Snapshot $snapshot;
  /** @var array<string, CaptureSchedule> */
  private array $schedules = [];

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'suggest-'.bin2hex(random_bytes(6));
    $this->user = new User("$marker@example.test");
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->outsider = new User("$marker-outsider@example.test");
    $this->outsider->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->group = (new SourceGroup())->setName("$marker-collection");
    $this->group->setOwner($this->user);
    $this->source = (new Source())->setLabel("$marker-source")->setUrl('https://example.test/orders');
    $this->other = (new Source())->setLabel("$marker-other")->setUrl('https://example.test/other');
    $this->group->addSource($this->source);
    $this->group->addSource($this->other);
    $this->snapshot = (new Snapshot())->setSource($this->source)->setRawData('{"count":1}')->setData(['count' => 1]);
    $this->snapshot->setStatusCode(200);
    foreach ([$this->user, $this->outsider, $this->group, $this->source, $this->other, $this->snapshot] as $entity) {
      $this->manager->persist($entity);
    }
    $make = function (string $name, string $target, ?Source $source): CaptureSchedule {
      $schedule = (new CaptureSchedule())->setOwner($this->user)->setName($name)->setTargetType($target)->setCronExpression('0 6 * * *');
      $target === CaptureSchedule::TARGET_SOURCE ? $schedule->setSource($source) : $schedule->setSourceGroup($this->group);
      $schedule->setComparisonMode(CaptureSchedule::COMPARE_NONE);
      $this->manager->persist($schedule);

      return $schedule;
    };
    $this->schedules = [
      'source' => $make("$marker-on-source", CaptureSchedule::TARGET_SOURCE, $this->source),
      'collection' => $make("$marker-on-collection", CaptureSchedule::TARGET_COLLECTION, null),
      'other' => $make("$marker-on-other", CaptureSchedule::TARGET_SOURCE, $this->other),
    ];
    $this->schedules['source']->setChecks([['kind' => 'path', 'target' => 'status', 'operator' => 'equals', 'value' => '200']]);
    $this->manager->flush();
  }

  public function _after(): void
  {
    $this->connection->executeStatement('DELETE FROM capture_schedule WHERE source_group_id = ? OR source_id IN (?, ?)', [$this->group->getId(), $this->source->getId(), $this->other->getId()]);
    $this->connection->executeStatement('DELETE FROM snapshot WHERE source_id = ?', [$this->source->getId()]);
    $this->connection->executeStatement('DELETE FROM source WHERE id IN (?, ?)', [$this->source->getId(), $this->other->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM ai_connector WHERE user_id = ?', [$this->user->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$this->user->getId(), $this->outsider->getId()]);
    $this->kernel->shutdown();
  }

  public function offersTheSchedulesOfTheSource(FunctionalTester $I): void
  {
    /** @var CaptureScheduleRepository $repository */
    $repository = $this->manager->getRepository(CaptureSchedule::class);
    $names = array_map(static fn (CaptureSchedule $schedule): string => (string) $schedule->getName(), $repository->capturing($this->source));
    Assert::assertSame([$this->schedules['collection']->getName(), $this->schedules['source']->getName()], $names);
  }

  public function addsOnlyValidRulesOnceAndWithinTheLimit(FunctionalTester $I): void
  {
    $schedule = $this->schedules['source'];
    $result = $schedule->addChecks([
      ['kind' => 'path', 'target' => 'status', 'operator' => 'equals', 'value' => '200'],
      ['kind' => 'path', 'target' => 'content', 'path' => 'count', 'operator' => 'gte', 'value' => '1'],
      ['kind' => 'path', 'target' => 'content', 'path' => 'count', 'operator' => 'gte', 'value' => 'many'],
    ]);
    Assert::assertSame(['added' => 1, 'full' => false], $result);
    Assert::assertCount(2, $schedule->getChecks());

    $many = array_map(static fn (int $i): array => ['kind' => 'path', 'target' => 'content', 'path' => "item$i", 'operator' => 'exists'], range(1, 30));
    Assert::assertSame(['added' => CheckRule::MAX_RULES - 2, 'full' => true], $schedule->addChecks($many));
    Assert::assertCount(CheckRule::MAX_RULES, $schedule->getChecks());
  }

  public function thePageAndItsFormsAreGuarded(FunctionalTester $I): void
  {
    $client = $this->login($this->user);
    $detail = $client->request('GET', self::BASE_URL.'/admin/snapshot/'.$this->snapshot->getUuid());
    $link = $detail->filter('a[href$="/admin/snapshot/'.$this->snapshot->getUuid().'/suggest-checks"]');
    Assert::assertCount(1, $link);

    $page = $client->click($link->link());
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    // Without an AI connector: a link to add one, no form.
    Assert::assertStringContainsString('Ajoutez un connecteur', $page->filter('.cs-empty')->text());
    Assert::assertCount(0, $page->filter('form[action$="/suggest-checks"]'));
    (new AiConnectorRepository($this->connection))->save($this->user, 0, 'Test', AiProvider::OpenAI, 'model', 'sealed', true, false);
    $page = $client->request('GET', self::BASE_URL.'/admin/snapshot/'.$this->snapshot->getUuid().'/suggest-checks');
    Assert::assertCount(1, $page->filter('form[action$="/suggest-checks"] select[name="connector"] option'));

    // Nothing suggested yet: nothing to add, whatever is posted.
    $token = $this->token($client);
    $client->request('POST', self::BASE_URL.'/admin/snapshot/'.$this->snapshot->getUuid().'/suggest-checks/add', [
      '_token' => $token, 'rules' => ['0'], 'schedule' => (string) $this->schedules['source']->getUuid(),
    ]);
    Assert::assertStringContainsString('Cochez au moins une règle.', $client->getResponse()->getContent());
    Assert::assertCount(1, $this->reload($this->schedules['source'])->getChecks());

    // Without a schedule, the page offers a new one on the source.
    $new = $client->request('GET', self::BASE_URL.'/admin/capture-schedule/new?source='.$this->source->getUuid());
    Assert::assertSame((string) $this->source->getUuid(), $new->filter('select[name="CaptureSchedule[source]"] option[selected]')->attr('value'));
    Assert::assertSame('source', $new->filter('input[name="CaptureSchedule[targetType]"][checked]')->attr('value'));

    // Neither the page nor its forms for whoever does not see the capture.
    $outsider = $this->login($this->outsider);
    $outsider->request('GET', self::BASE_URL.'/admin/snapshot/'.$this->snapshot->getUuid().'/suggest-checks');
    Assert::assertSame(404, $outsider->getResponse()->getStatusCode());
    $outsider->request('POST', self::BASE_URL.'/admin/snapshot/'.$this->snapshot->getUuid().'/suggest-checks', ['_token' => 'forged', 'connector' => '1']);
    Assert::assertContains($outsider->getResponse()->getStatusCode(), [403, 404]);
  }

  /** The CSRF token of the page's forms, shared by both. */
  private function token(HttpBrowser $client): string
  {
    $page = $client->request('GET', self::BASE_URL.'/admin/snapshot/'.$this->snapshot->getUuid().'/suggest-checks');

    return (string) $page->filter('form[action$="/suggest-checks"] input[name="_token"]')->attr('value');
  }

  private function reload(CaptureSchedule $schedule): CaptureSchedule
  {
    $this->manager->clear();

    return $this->manager->find(CaptureSchedule::class, $schedule->getId());
  }

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
