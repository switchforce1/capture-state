<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Ai\AiComparison;
use App\Ai\AiContentVerifier;
use App\Ai\AiProvider;
use App\Ai\AiUsage;
use App\Ai\ConnectorTester;
use App\Ai\ConnectorVault;
use App\Ai\ScheduleConnectorResolver;
use App\Check\ContentChecker;
use App\Check\JavaScriptSandbox;
use App\Check\ScheduleChecker;
use App\Entity\CaptureSchedule;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Kernel;
use App\Repository\AiConnectorRepository;
use App\Repository\AiUsageRepository;
use App\Translation\UserMessageException;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Psr\Log\NullLogger;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Translation\IdentityTranslator;
use Tests\Support\FunctionalTester;

/**
 * The tokens of each AI call, recorded for whom it was made, the usage page, and the monthly
 * ceiling of a schedule, which suspends its AI calls once reached.
 */
final class AiUsageCest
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
  private CaptureSchedule $schedule;
  private int $connector;
  private AiUsage $usage;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'usage-'.bin2hex(random_bytes(6));
    $this->user = new User("$marker@example.test");
    $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->outsider = new User("$marker-outsider@example.test");
    $this->outsider->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
    $this->group = (new SourceGroup())->setName("$marker-collection");
    $this->group->setOwner($this->user);
    $this->source = (new Source())->setLabel("$marker-products")->setUrl('https://example.test/products');
    $this->group->addSource($this->source);
    $this->schedule = (new CaptureSchedule())->setOwner($this->user)->setName("$marker-schedule")->setTargetType(CaptureSchedule::TARGET_SOURCE)
      ->setSource($this->source)->setCronExpression('0 6 * * *')->setComparisonMode(CaptureSchedule::COMPARE_NONE)->setAiTokenLimit(1000);
    foreach ([$this->user, $this->outsider, $this->group, $this->source, $this->schedule] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
    $connectors = new AiConnectorRepository($this->connection);
    $connectors->save($this->user, 0, 'Claude perso', AiProvider::Claude, 'claude-test', $this->vault()->seal('sk-test'), true, false);
    $this->connector = (int) $this->connection->fetchOne('SELECT id FROM ai_connector WHERE user_id = ?', [$this->user->getId()]);
    $this->schedule->setAiConnectorId($this->connector);
    $this->manager->flush();
    $this->usage = new AiUsage(new AiUsageRepository($this->connection), new NullLogger());
  }

  public function _after(): void
  {
    $this->connection->executeStatement('DELETE FROM ai_usage WHERE user_id IN (?, ?)', [$this->user->getId(), $this->outsider->getId()]);
    $this->connection->delete('capture_schedule', ['id' => $this->schedule->getId()]);
    $this->connection->delete('source', ['id' => $this->source->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM ai_connector WHERE user_id = ?', [$this->user->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$this->user->getId(), $this->outsider->getId()]);
    $this->kernel->shutdown();
  }

  public function recordsTheTokensOfEachCallForWhomItWasMade(FunctionalTester $I): void
  {
    $ai = new AiComparison(new MockHttpClient([
      new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => 'Réponse']], 'usage' => ['input_tokens' => 300, 'cache_read_input_tokens' => 20, 'output_tokens' => 40]])),
      new MockResponse(json_encode(['choices' => [['message' => ['content' => 'Réponse']]], 'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 30]])),
      new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => 'Sans compte']]])),
    ]), $this->usage);
    $userId = (int) $this->user->getId();

    $this->usage->within($userId, $this->connector, AiUsage::FEATURE_CHAT, null, fn () => $ai->complete(AiProvider::Claude, 'claude-test', 'k', 'Question', 'Prompt'));
    $this->usage->within($userId, $this->connector, AiUsage::FEATURE_CHECK, $this->schedule, fn () => $ai->complete(AiProvider::OpenAI, 'gpt-test', 'k', 'Question', 'Prompt'));
    // Outside any scope, the call is made but not attributed.
    $ai->complete(AiProvider::Claude, 'claude-test', 'k', 'Question', 'Prompt');

    $rows = $this->connection->fetchAllAssociative('SELECT connector_id, provider, model, feature, schedule_id, input_tokens, output_tokens FROM ai_usage WHERE user_id = ? ORDER BY id', [$userId]);
    Assert::assertSame([
      ['connector_id' => $this->connector, 'provider' => 'claude', 'model' => 'claude-test', 'feature' => 'chat', 'schedule_id' => null, 'input_tokens' => 320, 'output_tokens' => 40],
      ['connector_id' => $this->connector, 'provider' => 'openai', 'model' => 'gpt-test', 'feature' => 'check', 'schedule_id' => $this->schedule->getId(), 'input_tokens' => 120, 'output_tokens' => 30],
    ], $rows);

    // A connector of another user is never attributed.
    $this->usage->within((int) $this->outsider->getId(), $this->connector, AiUsage::FEATURE_CHAT, null, fn () => new AiComparison(new MockHttpClient(
      new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => 'R']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])),
    ), $this->usage)->complete(AiProvider::Claude, 'claude-test', 'k', 'Q', 'P'));
    Assert::assertNull($this->connection->fetchOne('SELECT connector_id FROM ai_usage WHERE user_id = ?', [$this->outsider->getId()]));
  }

  public function theCeilingSuspendsTheScheduleAiCalls(FunctionalTester $I): void
  {
    $sent = 0;
    $client = new MockHttpClient(function () use (&$sent): MockResponse {
      ++$sent;

      return new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => '{"results": [{"rule": 1, "passed": true, "reason": "Les prix sont positifs."}]}']], 'usage' => ['input_tokens' => 900, 'output_tokens' => 200]]));
    });
    $ai = new AiComparison($client, $this->usage);
    $checker = new ScheduleChecker(
      new ContentChecker(),
      new JavaScriptSandbox(dirname(__DIR__, 3), new NullLogger()),
      new AiContentVerifier($ai),
      new ScheduleConnectorResolver(new AiConnectorRepository($this->connection), $this->vault()),
      new IdentityTranslator(),
      $this->usage,
    );
    $this->schedule->setChecks([['kind' => 'ai', 'value' => 'Les prix sont positifs.']]);
    $snapshot = fn (): Snapshot => (new Snapshot())->setSource($this->source)->setData(['price' => 3])->setStatusCode(200);

    // Below the ceiling: the AI answers, and its 1 100 tokens count for the schedule.
    $results = $checker->check($this->schedule, [$snapshot()]);
    Assert::assertTrue($results[0]['passed']);
    Assert::assertSame(1100, (new AiUsageRepository($this->connection))->scheduleTokensThisMonth((int) $this->schedule->getId()));

    // Beyond: no request, the rule reports the ceiling.
    $results = $checker->check($this->schedule, [$snapshot()]);
    Assert::assertSame(1, $sent);
    Assert::assertFalse($results[0]['passed']);
    // The key, as IdentityTranslator gives it, with its parameters substituted.
    Assert::assertSame('ai_usage.error.schedule_1000', $results[0]['reason']);

    // Outside the schedule, the same connector is not limited.
    $this->usage->within((int) $this->user->getId(), $this->connector, AiUsage::FEATURE_CHAT, null, fn () => $ai->complete(AiProvider::Claude, 'claude-test', 'k', 'Q', 'P'));
    Assert::assertSame(2, $sent);
    // A higher ceiling lets the calls through again.
    $this->schedule->setAiTokenLimit(5000);
    $this->usage->within((int) $this->user->getId(), $this->connector, AiUsage::FEATURE_CHECK, $this->schedule, fn () => $ai->complete(AiProvider::Claude, 'claude-test', 'k', 'Q', 'P'));
    Assert::assertSame(3, $sent);
    $this->schedule->setAiTokenLimit(1000);
    $I->expectThrowable(
      new UserMessageException('ai_usage.error.schedule_limit', ['used' => 2200, 'limit' => 1000]),
      fn () => $this->usage->within((int) $this->user->getId(), $this->connector, AiUsage::FEATURE_CHECK, $this->schedule, fn () => $ai->complete(AiProvider::Claude, 'claude-test', 'k', 'Q', 'P')),
    );
  }

  public function aSavedKeyIsTestedByItsOwner(FunctionalTester $I): void
  {
    $vault = $this->vault();
    $this->connection->update('ai_connector', ['sealed_key' => $vault->seal('saved-key'), 'enabled' => 0, 'preferred' => 0], ['id' => $this->connector]);
    $before = $this->testCalls();
    $answers = new MockHttpClient([
      function (string $method, string $url, array $options) use ($I): MockResponse {
        $I->assertStringContainsString('saved-key', json_encode($options['normalized_headers']));

        return new MockResponse('{"content":[{"type":"text","text":"OK"}],"choices":[{"message":{"content":"OK"}}],"usage":{"input_tokens":9,"output_tokens":1,"prompt_tokens":9,"completion_tokens":1}}');
      },
      new MockResponse('{"error":{"type":"authentication_error"}}', ['http_code' => 401]),
    ]);
    $tester = new ConnectorTester(new AiConnectorRepository($this->connection), $vault, new AiComparison($answers, $this->usage), $this->usage);
    $I->assertNull($tester->test($this->outsider, $this->connector));
    $I->assertGreaterThan(0, $tester->test($this->user, $this->connector), 'A disabled one too.');
    $I->assertSame($before + 1, $this->testCalls());
    try {
      $tester->test($this->user, $this->connector);
      $I->fail('The key is refused.');
    } catch (UserMessageException $error) {
      $I->assertSame('error.ai_key_refused', $error->trans(new IdentityTranslator()));
    }
    // Sealed with another key: no call.
    $this->connection->update('ai_connector', ['sealed_key' => (new ConnectorVault(base64_encode(random_bytes(32))))->seal('x')], ['id' => $this->connector]);
    $I->expectThrowable(UserMessageException::class, fn () => $tester->test($this->user, $this->connector));
    $I->assertSame(2, $answers->getRequestsCount());

    $connector = $this->connection->fetchOne('SELECT uuid FROM ai_connector WHERE id = ?', [$this->connector]);
    $client = $this->login($this->user);
    $page = $client->request('GET', self::BASE_URL.'/admin/settings/ai');
    $button = $page->filter('#connector-'.$connector.' summary button[data-cs-connector-test]');
    Assert::assertCount(1, $button);
    // The key is shown as saved, never sent back.
    $field = $page->filter('#connector-'.$connector.' input[name="secret"]');
    Assert::assertStringContainsString('•', (string) $field->attr('placeholder'));
    Assert::assertNull($field->attr('value'));
    Assert::assertStringNotContainsString('saved-key', $page->html());
    $token = $page->filter('#'.$button->attr('form').' input[name="_token"]')->attr('value');
    $page = $client->request('POST', self::BASE_URL.'/admin/settings/ai/'.$connector.'/test', ['_token' => $token]);
    Assert::assertStringContainsString('illisible', $page->filter('#connector-'.$connector.' .ai-connector-tested.is-failed')->text());
    Assert::assertCount(0, $client->request('GET', self::BASE_URL.'/admin/settings/ai')->filter('.ai-connector-tested'), 'Shown once.');
    $outsider = $this->login($this->outsider);
    $token = $outsider->request('GET', self::BASE_URL.'/admin/settings/ai/new')->filter('input[name="_token"]')->attr('value');
    $outsider->request('POST', self::BASE_URL.'/admin/settings/ai/'.$connector.'/test', ['_token' => $token]);
    Assert::assertSame(404, $outsider->getResponse()->getStatusCode());
  }

  private function testCalls(): int
  {
    return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ai_usage WHERE user_id = ? AND feature = ?', [$this->user->getId(), AiUsage::FEATURE_TEST]);
  }

  public function thePageShowsOnlyTheUsersOwnUsage(FunctionalTester $I): void
  {
    $repository = new AiUsageRepository($this->connection);
    $repository->record((int) $this->user->getId(), $this->connector, 'claude', 'claude-test', AiUsage::FEATURE_ANALYSIS, (int) $this->schedule->getId(), 1500, 500);
    $repository->record((int) $this->user->getId(), $this->connector, 'claude', 'claude-test', AiUsage::FEATURE_CHAT, null, 100, 50);
    $repository->record((int) $this->outsider->getId(), null, 'openai', 'gpt-outsider', AiUsage::FEATURE_CHAT, null, 99999, 1);

    $client = $this->login($this->user);
    $page = $client->request('GET', self::BASE_URL.'/admin/settings/ai-usage');
    Assert::assertSame(200, $client->getResponse()->getStatusCode());
    $table = $page->filter('table.cs-ai-usage')->text();
    Assert::assertStringContainsString('Claude perso', $table);
    Assert::assertStringContainsString('2 150', str_replace("\u{202F}", ' ', str_replace("\u{A0}", ' ', $table)));
    Assert::assertStringNotContainsString('gpt-outsider', $page->html());
    $details = $page->filter('#ai-usage-details')->text();
    Assert::assertStringContainsString('Analyses', $details);
    Assert::assertStringContainsString('Discussions', $details);
    Assert::assertStringContainsString($this->schedule->getName(), $details);

    // The schedule shows its month against its ceiling, which its wizard edits.
    $detail = $client->request('GET', self::BASE_URL.'/admin/capture-schedule/'.$this->schedule->getUuid());
    Assert::assertStringContainsString('sur 1', str_replace(["\u{202F}", "\u{A0}"], ' ', $detail->text()));
    $edit = $client->request('GET', self::BASE_URL.'/admin/capture-schedule/'.$this->schedule->getUuid().'/edit');
    Assert::assertSame('1000', $edit->filter('input[name="CaptureSchedule[aiTokenLimit]"]')->attr('value'));

    $outsider = $this->login($this->outsider);
    $page = $outsider->request('GET', self::BASE_URL.'/admin/settings/ai-usage');
    Assert::assertStringNotContainsString('Claude perso', $page->html());
  }

  private function vault(): ConnectorVault
  {
    return new ConnectorVault((string) $_SERVER['AI_CONNECTOR_KEY']);
  }

  private function login(User $user): HttpBrowser
  {
    $client = new HttpBrowser(HttpClient::create());
    $client->request('GET', self::BASE_URL.'/login');
    $client->submitForm('Se connecter', ['_username' => $user->getUserIdentifier(), '_password' => self::PASSWORD]);

    return $client;
  }
}
