<?php

namespace Tests\Unit\Ai;

use App\Ai\AiComparison;
use App\Ai\AiProvider;
use App\Ai\ConnectorVault;
use App\Builder\ComparisonBuilder;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Translation\UserMessageException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\UnitTester;

final class AiComparisonCest
{
  public function encryptsKeysWithFreshNonces(UnitTester $I): void
  {
    $vault = new ConnectorVault(base64_encode(random_bytes(32)));
    $sealed = $vault->seal('test-secret');
    $I->assertNotSame($sealed, $vault->seal('test-secret'));
    $I->assertSame('test-secret', $vault->open($sealed));
  }

  public function sendsTheDiffToEachProvider(UnitTester $I): void
  {
    $diff = '{"snapshot1":{"stock":1},"snapshot2":{"stock":2}}';
    foreach (AiProvider::cases() as $provider) {
      $client = new MockHttpClient(function ($method, $url, $options) use ($I, $provider, $diff) {
        $I->assertSame('POST', $method);
        $I->assertSame($provider->endpoint(), $url);
        $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
        $I->assertSame('test-model', $body['model']);
        $I->assertSame(['role' => 'user', 'content' => $diff], end($body['messages']));
        $I->assertStringContainsString('Markdown CommonMark', $body['system'] ?? $body['messages'][0]['content']);
        if ($provider === AiProvider::Claude) {
          $I->assertArrayHasKey('system', $body);
          $I->assertArrayHasKey('x-api-key', $options['normalized_headers']);
          return new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => "```markdown\n## Synthèse\n```"]]], JSON_THROW_ON_ERROR));
        }
        $I->assertArrayHasKey('authorization', $options['normalized_headers']);
        return new MockResponse('{"choices":[{"message":{"content":"## Synthèse"}}]}');
      });
      $ai = new AiComparison($client);
      $I->assertSame('## Synthèse', $ai->explain($provider, 'test-model', 'test-key', $diff));
      $ai->explain($provider, 'test-model', 'test-key', '[]');
      $I->assertSame(1, $client->getRequestsCount());
    }
  }

  public function explainsProviderErrorsWithoutExposingTheirResponse(UnitTester $I): void
  {
    foreach ([
      [404, 'model_not_found', 'error.ai_model_not_found', ['model' => 'id-1']],
      [401, 'invalid_api_key', 'error.ai_key_refused', []],
      [429, 'insufficient_quota', 'error.ai_quota', []],
      [429, 'credit_balance_exhausted', 'error.ai_quota', []],
    ] as [$status, $code, $expected, $parameters]) {
      $response = new MockResponse(json_encode([
        'error' => ['code' => $code, 'message' => 'provider-private-details'],
      ], JSON_THROW_ON_ERROR), ['http_code' => $status]);
      $ai = new AiComparison(new MockHttpClient($response));

      try {
        $ai->explain(AiProvider::OpenAI, 'id-1', 'test-key', '{"snapshot1":1,"snapshot2":2}');
        $I->fail('A provider error should stop the analysis.');
      } catch (UserMessageException $exception) {
        // The message is a translation key: the provider response never reaches the user.
        $I->assertSame($expected, $exception->getMessage());
        $I->assertSame($parameters, $exception->getParameters());
      }
    }
  }

  public function sendsBothCompleteCaptures(UnitTester $I): void
  {
    $first = '{"stock":1,"unchanged":{},"id":18446744073709551615}';
    $second = '{"stock":2,"unchanged":{},"id":18446744073709551615}';
    $comparison = (new Comparison())
      ->setSnapshot1((new Snapshot())->setRawData($first))
      ->setSnapshot2((new Snapshot())->setRawData($second));
    $payload = (new ComparisonBuilder())->fullCapturePayload($comparison);
    $I->assertSame('{"snapshot1":'.$first.',"snapshot2":'.$second.'}', $payload);

    $client = new MockHttpClient(function ($method, $url, $options) use ($I, $payload) {
      $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
      $I->assertSame([
        ['role' => 'system', 'content' => AiComparison::SYSTEM_PROMPT],
        ['role' => 'user', 'content' => $payload],
      ], $body['messages']);

      return new MockResponse('{"choices":[{"message":{"content":"## Synthèse"}}]}');
    });
    (new AiComparison($client))->explain(AiProvider::OpenAI, 'test-model', 'test-key', $payload, AiComparison::SYSTEM_PROMPT);
    $I->assertSame(1, $client->getRequestsCount());
  }

  public function asksForAnAnswerInTheInterfaceLanguage(UnitTester $I): void
  {
    $I->assertSame(AiComparison::SYSTEM_PROMPT, AiComparison::promptFor(AiComparison::SYSTEM_PROMPT, 'fr'));
    foreach (['en' => ['en anglais', '« Summary »'], 'es' => ['en espagnol', '« Resumen »'], 'pt' => ['en portugais', '« Síntese »']] as $locale => [$language, $heading]) {
      $system = AiComparison::promptFor(AiComparison::SYSTEM_PROMPT, $locale);
      $I->assertStringContainsString('Réponds '.$language, $system);
      $I->assertStringContainsString($heading, $system);
      $I->assertStringNotContainsString('français', $system);
      $I->assertStringContainsString('Interprète '.$language, AiComparison::promptFor(AiComparison::DIFF_PROMPT, $locale));
    }
  }
}
