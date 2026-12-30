<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\Environment;
use App\Entity\Source;
use App\Entity\User;
use App\Kernel;
use App\Repository\ApiTokenRepository;
use App\Repository\NotificationChannelRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * Writing through the API and MCP: collections, sources and schedules created and changed like
 * their admin forms, request secrets accepted but never read back, only on what the user sees,
 * within limiter.api_action.
 */
final class ApiWriteCest
{
  private const BASE_URL = 'http://nginx';
  private const SECRET = 'cs-write-secret-value';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
  private User $outsider;
  private Environment $environment;
  private Environment $otherEnvironment;
  private string $token;
  private string $outsiderToken;
  private int $outsiderChannel;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'write-'.bin2hex(random_bytes(6));
    $this->user = new User("$marker@example.test");
    $this->user->setPassword('-');
    $this->outsider = new User("$marker-outsider@example.test");
    $this->outsider->setPassword('-');
    $this->environment = (new Environment())->setName("$marker-staging")->setOwner($this->user)->setVariables(['baseUrl' => 'https://staging.example.test']);
    $this->otherEnvironment = (new Environment())->setName("$marker-other")->setOwner($this->outsider);
    foreach ([$this->user, $this->outsider, $this->environment, $this->otherEnvironment] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
    $tokens = new ApiTokenRepository($this->connection);
    $this->token = $tokens->create((int) $this->user->getId(), 'agent', 30)['token'];
    $this->outsiderToken = $tokens->create((int) $this->outsider->getId(), 'agent', 30)['token'];
    $this->outsiderChannel = (new NotificationChannelRepository($this->connection))->create((int) $this->outsider->getId(), 'ops', 'webhook', 'sealed', 'h***', null, 'none', null, 'fr');
  }

  public function _after(): void
  {
    $users = [$this->user->getId(), $this->outsider->getId()];
    $this->connection->executeStatement('DELETE FROM capture_schedule WHERE owner_id IN (?, ?)', $users);
    $this->connection->executeStatement('DELETE FROM source WHERE source_group_id IN (SELECT id FROM source_group WHERE owner_id IN (?, ?))', $users);
    $this->connection->executeStatement('DELETE FROM source_group WHERE owner_id IN (?, ?)', $users);
    $this->connection->executeStatement('DELETE FROM environment WHERE owner_id IN (?, ?)', $users);
    $this->connection->executeStatement('DELETE FROM notification_channel WHERE user_id IN (?, ?)', $users);
    $this->connection->executeStatement('DELETE FROM api_token WHERE user_id IN (?, ?)', $users);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', $users);
    $this->kernel->shutdown();
  }

  public function setsUpAMonitoringFromScratch(FunctionalTester $I): void
  {
    // A collection, with the user's environment as default.
    [$status, $body] = $this->call('POST', '/api/v1/collections', $this->token, [
      'name' => 'Boutique', 'description' => '<b>API</b> publique', 'retention_days' => 30,
      'default_environment' => $this->environment->getName(), 'comparison_rules' => "ignore data.meta.generatedAt",
    ]);
    Assert::assertSame(201, $status, json_encode($body));
    $collection = $body['data'];
    Assert::assertSame(['Boutique', $this->user->getUserIdentifier(), 30, $this->environment->getUuid(), 'ignore data.meta.generatedAt'], [$collection['name'], $collection['owner'], $collection['retention_days'], $collection['default_environment']['id'], $collection['comparison_rules']]);
    Assert::assertSame('&lt;b&gt;API&lt;/b&gt; publique', $collection['description'], 'Plain text, escaped for the admin.');

    // A source with its secrets: accepted, never read back.
    [$status, $body] = $this->call('POST', '/api/v1/sources', $this->token, [
      'collection_id' => $collection['id'], 'label' => 'Produits', 'url' => '{{baseUrl}}/products', 'type' => 'json_url',
      'headers' => ['Authorization' => 'Bearer '.self::SECRET, 'Accept-Language' => 'fr'],
      'cookies' => ['session' => self::SECRET], 'options' => ['auth_bearer' => self::SECRET], 'body' => ['q' => self::SECRET],
    ]);
    Assert::assertSame(201, $status, json_encode($body));
    $source = $body['data'];
    Assert::assertSame(['JSON_URL', 'GET', ['Authorization', 'Accept-Language']], [$source['type'], $source['method'], $source['header_names']]);
    Assert::assertSame(['cookies' => true, 'query' => false, 'body' => true, 'options' => true], $source['request']);
    foreach ([json_encode($body), $this->call('GET', '/api/v1/sources/'.$source['id'], $this->token)[2], $this->call('GET', '/api/v1/collections/'.$collection['id'], $this->token)[2]] as $text) {
      Assert::assertStringNotContainsString(self::SECRET, $text);
    }
    $stored = $this->manager->getRepository(Source::class)->findOneBy(['uuid' => $source['id']]);
    Assert::assertSame('{"session":"cs-write-secret-value"}', $stored->getCookies());
    Assert::assertStringNotContainsString(self::SECRET, (string) $this->connection->fetchOne('SELECT cookies FROM source WHERE uuid = ?', [$source['id']]), 'Sealed in the database.');

    // Changed: only what is given; null clears.
    [$status, $body] = $this->call('PATCH', '/api/v1/sources/'.$source['id'], $this->token, ['cookies' => null, 'method' => 'post']);
    Assert::assertSame(200, $status, json_encode($body));
    Assert::assertSame(['POST', false, true, 'Produits'], [$body['data']['method'], $body['data']['request']['cookies'], $body['data']['request']['options'], $body['data']['label']]);
    $this->manager->clear();
    Assert::assertSame('{"auth_bearer":"cs-write-secret-value"}', $this->manager->getRepository(Source::class)->findOneBy(['uuid' => $source['id']])->getOptions());

    // A schedule on it, with checks, disabled for runs on demand.
    [$status, $body] = $this->call('POST', '/api/v1/schedules', $this->token, [
      'name' => 'Produits chaque matin', 'target_type' => 'source', 'target_id' => $source['id'], 'cron_expression' => '0 6 * * 1-5',
      'timezone' => 'Europe/Paris', 'comparison_mode' => 'previous', 'notify' => 'problems',
      'checks' => [['kind' => 'path', 'target' => 'status', 'operator' => 'equals', 'value' => '200'], ['kind' => 'path', 'path' => 'items', 'operator' => 'exists']],
    ]);
    Assert::assertSame(201, $status, json_encode($body));
    $schedule = $body['data'];
    Assert::assertSame([true, 'problems', 2, $source['id']], [$schedule['enabled'], $schedule['notify'], $schedule['check_count'], $schedule['source']['id']]);
    Assert::assertNotNull($schedule['next_run_at']);
    Assert::assertSame('content', $schedule['checks'][1]['target']);

    [$status, $body] = $this->call('PATCH', '/api/v1/schedules/'.$schedule['id'], $this->token, ['enabled' => false, 'checks' => []]);
    Assert::assertSame(200, $status, json_encode($body));
    Assert::assertSame([false, null, 0], [$body['data']['enabled'], $body['data']['next_run_at'], $body['data']['check_count']]);

    // Through MCP: the same writes as tools, changes marked destructive for the assistant to confirm.
    $tools = array_column($this->call('POST', '/mcp', $this->token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])[1]['result']['tools'], null, 'name');
    foreach (['create_collection' => false, 'update_collection' => true, 'create_source' => false, 'update_source' => true, 'create_schedule' => false, 'update_schedule' => true] as $tool => $destructive) {
      Assert::assertSame([false, $destructive], [$tools[$tool]['annotations']['readOnlyHint'], $tools[$tool]['annotations']['destructiveHint']], $tool);
    }
    $result = $this->tool($this->token, 'update_source', ['source_id' => $source['id'], 'label' => 'Produits v2', 'query' => ['page' => 1]]);
    Assert::assertFalse($result['isError'], json_encode($result));
    Assert::assertSame(['Produits v2', true], [$result['structuredContent']['label'], $result['structuredContent']['request']['query']]);
    $result = $this->tool($this->token, 'create_collection', ['name' => 'Par MCP']);
    Assert::assertSame('Par MCP', $result['structuredContent']['name']);
  }

  public function refusesWhatTheUserCannotReachOrWhatIsInvalid(FunctionalTester $I): void
  {
    $collection = $this->call('POST', '/api/v1/collections', $this->token, ['name' => 'Privée'])[1]['data'];
    $source = $this->call('POST', '/api/v1/sources', $this->token, ['collection_id' => $collection['id'], 'label' => 'A', 'url' => 'https://example.test/a'])[1]['data'];

    // Another user reaches neither the collection nor the source.
    Assert::assertSame(404, $this->call('POST', '/api/v1/sources', $this->outsiderToken, ['collection_id' => $collection['id'], 'label' => 'B', 'url' => 'https://example.test/b'])[0]);
    Assert::assertSame(404, $this->call('PATCH', '/api/v1/sources/'.$source['id'], $this->outsiderToken, ['url' => 'https://evil.test/'])[0]);
    Assert::assertSame(404, $this->call('PATCH', '/api/v1/collections/'.$collection['id'], $this->outsiderToken, ['name' => 'x'])[0]);
    Assert::assertSame(404, $this->call('POST', '/api/v1/schedules', $this->outsiderToken, ['name' => 'x', 'target_type' => 'source', 'target_id' => $source['id'], 'cron_expression' => '0 6 * * *'])[0]);
    Assert::assertTrue($this->tool($this->outsiderToken, 'update_collection', ['collection_id' => $collection['id'], 'name' => 'x'])['isError']);
    // Nor someone else's environment, or channel.
    Assert::assertSame(404, $this->call('PATCH', '/api/v1/collections/'.$collection['id'], $this->token, ['default_environment' => $this->otherEnvironment->getUuid()])[0]);

    foreach ([
      [['url' => 'ftp://example.test'], 'url'],
      [['options' => ['proxy' => 'http://attacker.test']], 'options'],
      [['headers' => ['Bad Header' => 'x']], 'headers'],
      [['headers' => ['X-Test' => "a\r\nInjected: 1"]], 'headers'],
      [['collection_id' => 999999999], 'collection_id'],
      [['type' => 'PDF'], 'type'],
      [['owner' => 1], 'owner'],
    ] as [$change, $parameter]) {
      [$status, $body] = $this->call('PATCH', '/api/v1/sources/'.$source['id'], $this->token, $change);
      Assert::assertSame([422, 'invalid_parameter'], [$status, $body['error']['code']], $parameter);
      Assert::assertStringContainsString($parameter, $body['error']['message']);
    }
    [$status, $body] = $this->call('POST', '/api/v1/sources', $this->token, ['collection_id' => $collection['id'], 'url' => 'https://example.test/c']);
    Assert::assertSame([422, 'missing_parameter'], [$status, $body['error']['code']]);

    // The entity's own constraints, as in the admin: a cron too frequent, a comparison rule that does not parse.
    $schedule = ['name' => 'Trop souvent', 'target_type' => 'source', 'target_id' => $source['id'], 'cron_expression' => '*/5 * * * *'];
    [$status, $body] = $this->call('POST', '/api/v1/schedules', $this->token, $schedule);
    Assert::assertSame([422, 'validation_failed'], [$status, $body['error']['code']]);
    Assert::assertStringStartsWith('cronExpression: ', $body['error']['details'][0]);
    [$status, $body] = $this->call('PATCH', '/api/v1/collections/'.$collection['id'], $this->token, ['comparison_rules' => 'nonsense rule']);
    Assert::assertSame([422, 'validation_failed'], [$status, $body['error']['code']]);
    [$status, $body] = $this->call('POST', '/api/v1/schedules', $this->token, ['cron_expression' => '0 6 * * *', 'checks' => [['kind' => 'path', 'operator' => 'equals', 'value' => '1']]] + $schedule);
    Assert::assertSame([422, 'validation_failed'], [$status, $body['error']['code']], 'A content rule without its path.');
    Assert::assertSame(422, $this->call('POST', '/api/v1/schedules', $this->token, ['cron_expression' => '0 6 * * *', 'channel_ids' => [$this->outsiderChannel]] + $schedule)[0], 'Only the owner\'s channels.');
    Assert::assertSame(422, $this->call('POST', '/api/v1/schedules', $this->token, array_merge($schedule, ['cron_expression' => '0 6 * * *', 'target_id' => null]))[0]);
    // A target the user does not see.
    Assert::assertSame(404, $this->call('POST', '/api/v1/schedules', $this->token, array_merge($schedule, ['cron_expression' => '0 6 * * *', 'target_type' => 'journey', 'target_id' => 999999999]))[0], 'Not a journey of the user.');
    Assert::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM capture_schedule WHERE owner_id = ?', [$this->user->getId()]), 'Nothing saved.');
  }

  public function writesCountAgainstTheActionLimit(FunctionalTester $I): void
  {
    $collection = $this->call('POST', '/api/v1/collections', $this->token, ['name' => 'Limite'])[1]['data'];
    $statuses = [];
    // 30 actions per user in 10 minutes, the creation included.
    for ($i = 1; $i <= 30; ++$i) {
      $statuses[] = $this->call('PATCH', '/api/v1/collections/'.$collection['id'], $this->token, ['name' => "Limite $i"])[0];
    }
    Assert::assertSame(array_merge(array_fill(0, 29, 200), [429]), $statuses);
    Assert::assertSame('Limite 29', $this->call('GET', '/api/v1/collections/'.$collection['id'], $this->token)[1]['data']['name']);
  }

  /** @return array<string, mixed> */
  private function tool(string $token, string $name, array $arguments): array
  {
    return $this->call('POST', '/mcp', $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]])[1]['result'];
  }

  /** @return array{int, mixed, string} */
  private function call(string $method, string $path, ?string $token, ?array $json = null): array
  {
    $options = ['headers' => $token === null ? [] : ['Authorization' => "Bearer $token"]];
    if ($json !== null) {
      $options['json'] = $json;
    }
    $response = HttpClient::create()->request($method, self::BASE_URL.$path, $options);
    $content = $response->getContent(false);

    return [$response->getStatusCode(), $content === '' ? null : json_decode($content, true), $content];
  }
}
