<?php

declare(strict_types=1);

namespace Tests\Functional\Admin;

use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Identifier\Uuids;
use App\Kernel;
use App\Repository\ApiTokenRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Support\FunctionalTester;

/**
 * Following a schedule run from a pipeline: POST /schedules/{id}/run gives the run, GET /runs/{id}
 * and the get_run tool give its outcome, only to whoever sees its schedule.
 */
final class ApiRunsCest
{
  private const BASE_URL = 'http://nginx';

  private Kernel $kernel;
  private EntityManagerInterface $manager;
  private Connection $connection;
  private User $user;
  private User $outsider;
  private SourceGroup $group;
  private Source $source;
  private CaptureSchedule $schedule;
  private string $token;
  private string $outsiderToken;

  public function _before(): void
  {
    (new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
    $this->kernel = new Kernel($_SERVER['APP_ENV'], false);
    $this->kernel->boot();
    $this->manager = $this->kernel->getContainer()->get('doctrine')->getManager();
    $this->connection = $this->manager->getConnection();
    $marker = 'runs-'.bin2hex(random_bytes(6));
    $this->user = new User("$marker@example.test");
    $this->user->setPassword('-');
    $this->outsider = new User("$marker-outsider@example.test");
    $this->outsider->setPassword('-');
    $this->group = (new SourceGroup())->setName("$marker-collection");
    $this->group->setOwner($this->user);
    $this->source = (new Source())->setLabel("$marker-products")->setUrl('https://example.test/products');
    $this->group->addSource($this->source);
    // Disabled: it only runs when asked, as a pipeline does.
    $this->schedule = (new CaptureSchedule())->setOwner($this->user)->setName("$marker-schedule")->setTargetType(CaptureSchedule::TARGET_SOURCE)
      ->setSource($this->source)->setCronExpression('0 6 * * *')->setComparisonMode(CaptureSchedule::COMPARE_NONE)->setEnabled(false);
    foreach ([$this->user, $this->outsider, $this->group, $this->source, $this->schedule] as $entity) {
      $this->manager->persist($entity);
    }
    $this->manager->flush();
    $tokens = new ApiTokenRepository($this->connection);
    $this->token = $tokens->create((int) $this->user->getId(), 'CI', 30)['token'];
    $this->outsiderToken = $tokens->create((int) $this->outsider->getId(), 'CI', 30)['token'];
  }

  public function _after(): void
  {
    $this->connection->executeStatement('DELETE FROM messenger_messages WHERE body LIKE ?', ['%RunCaptureSchedule%'.$this->schedule->getId().'%']);
    $this->connection->delete('capture_schedule', ['id' => $this->schedule->getId()]);
    $this->connection->delete('source', ['id' => $this->source->getId()]);
    $this->connection->delete('source_group', ['id' => $this->group->getId()]);
    $this->connection->executeStatement('DELETE FROM api_token WHERE user_id IN (?, ?)', [$this->user->getId(), $this->outsider->getId()]);
    $this->connection->executeStatement('DELETE FROM app_user WHERE id IN (?, ?)', [$this->user->getId(), $this->outsider->getId()]);
    $this->kernel->shutdown();
  }

  public function givesTheOutcomeOfARunToWhoeverSeesItsSchedule(FunctionalTester $I): void
  {
    $run = $this->finished(CaptureSchedule::STATUS_SUCCESS, changed: 2, breaking: 1);
    $run->setCheckResults([
      ['source' => $this->source->getLabel(), 'rule' => ['kind' => 'path', 'target' => 'status', 'path' => null, 'operator' => 'equals', 'value' => '200'], 'passed' => true, 'actual' => '200', 'reason' => null],
      ['source' => $this->source->getLabel(), 'rule' => ['kind' => 'path', 'target' => 'content', 'path' => 'items[0].price', 'operator' => 'gte', 'value' => '0.01'], 'passed' => false, 'actual' => '0', 'reason' => null],
    ]);
    $this->manager->flush();

    [$status, $body] = $this->call('GET', '/api/v1/runs/'.$run->getUuid(), $this->token);
    Assert::assertSame(200, $status);
    $data = $body['data'];
    Assert::assertSame(['id' => $this->schedule->getUuid(), 'name' => $this->schedule->getName()], $data['schedule']);
    Assert::assertSame([true, 'changed', 2, 1], [$data['done'], $data['outcome'], $data['changed_comparisons'], $data['breaking_changes']]);
    Assert::assertSame('/admin/capture-schedule/'.$this->schedule->getUuid().'#run-'.$run->getUuid(), parse_url($data['url'], PHP_URL_PATH).'#'.parse_url($data['url'], PHP_URL_FRAGMENT));
    Assert::assertCount(1, $data['failed_check_details']);
    Assert::assertSame(['items[0].price', '0'], [$data['failed_check_details'][0]['path'], $data['failed_check_details'][0]['actual']]);

    // The same through MCP.
    [, $body] = $this->call('POST', '/mcp', $this->token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_run', 'arguments' => ['run_id' => $run->getUuid()]]]);
    Assert::assertSame('changed', $body['result']['structuredContent']['outcome'] ?? json_decode($body['result']['content'][0]['text'], true)['outcome']);

    // Another user's token: no such run.
    Assert::assertSame(404, $this->call('GET', '/api/v1/runs/'.$run->getUuid(), $this->outsiderToken)[0]);
    [, $body] = $this->call('POST', '/mcp', $this->outsiderToken, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_run', 'arguments' => ['run_id' => $run->getUuid()]]]);
    Assert::assertTrue($body['result']['isError']);
    Assert::assertSame(401, $this->call('GET', '/api/v1/runs/'.$run->getUuid(), null)[0]);
  }

  public function anOutcomeForEachStatus(FunctionalTester $I): void
  {
    foreach ([
      [CaptureSchedule::STATUS_SUCCESS, 0, 'passed'],
      [CaptureSchedule::STATUS_CHECKS_FAILED, 0, 'failed'],
      [CaptureSchedule::STATUS_PARTIAL, 0, 'failed'],
      [CaptureSchedule::STATUS_FAILED, 0, 'failed'],
    ] as [$status, $changed, $outcome]) {
      $run = $this->finished($status, $changed);
      Assert::assertSame($outcome, $this->call('GET', '/api/v1/runs/'.$run->getUuid(), $this->token)[1]['data']['outcome'], $status);
    }
  }

  public function runningAScheduleGivesTheRunToFollow(FunctionalTester $I): void
  {
    [$status, $body] = $this->call('POST', '/api/v1/schedules/'.$this->schedule->getUuid().'/run', $this->token);
    Assert::assertSame(202, $status);
    $run = $body['data']['run'];
    Assert::assertTrue(Uuids::isValid($run['id']));
    Assert::assertContains($run['outcome'], ['pending', 'failed', 'passed'], 'Queued, unless the worker was quicker.');
    Assert::assertSame($run['id'], $this->call('GET', '/api/v1/runs/'.$run['id'], $this->token)[1]['data']['id']);
  }

  private function finished(string $status, int $changed = 0, int $breaking = 0): CaptureScheduleRun
  {
    $run = new CaptureScheduleRun($this->schedule, true, new \DateTimeImmutable('-1 minute'));
    $run->start(new \DateTimeImmutable('-1 minute'));
    $run->finish($status, null, new \DateTimeImmutable());
    $run->setChangedComparisons($changed)->setBreakingChanges($breaking);
    $this->manager->persist($run);
    $this->manager->flush();

    return $run;
  }

  /** @return array{int, mixed} */
  private function call(string $method, string $path, ?string $token, ?array $json = null): array
  {
    $options = ['headers' => $token === null ? [] : ['Authorization' => "Bearer $token"]];
    if ($json !== null) {
      $options['json'] = $json;
    }
    $response = HttpClient::create()->request($method, self::BASE_URL.$path, $options);
    $content = $response->getContent(false);

    return [$response->getStatusCode(), $content === '' ? null : json_decode($content, true)];
  }
}
