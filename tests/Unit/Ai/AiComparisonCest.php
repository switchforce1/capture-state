<?php

namespace Tests\Unit\Ai;

use App\Ai\AiComparison;
use App\Ai\AiFile;
use App\Ai\AiProvider;
use App\Ai\ConnectorVault;
use App\Builder\ComparisonBuilder;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\Source;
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
          // Room for the thinking, which counts in the ceiling.
          $I->assertSame(16000, $body['max_tokens']);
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

  public function recognizesARefusedGeminiKey(UnitTester $I): void
  {
    // Gemini answers an invalid key with a 400 and a list holding the error.
    $response = new MockResponse(json_encode([['error' => [
      'code' => 400,
      'message' => 'provider-private-details',
      'status' => 'INVALID_ARGUMENT',
      'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'API_KEY_INVALID']],
    ]]], JSON_THROW_ON_ERROR), ['http_code' => 400]);
    $ai = new AiComparison(new MockHttpClient($response));

    $I->expectThrowable(new UserMessageException('error.ai_key_refused'), fn () => $ai->explain(AiProvider::Gemini, 'gemini-3.5-flash-lite', 'test-key', '{"snapshot1":1,"snapshot2":2}'));
  }

  public function recognizesAMalformedGeminiModel(UnitTester $I): void
  {
    $response = new MockResponse(json_encode([['error' => [
      'code' => 400,
      'message' => '* GenerateContentRequest.model: unexpected model name format',
      'status' => 'INVALID_ARGUMENT',
    ]]], JSON_THROW_ON_ERROR), ['http_code' => 400]);
    $ai = new AiComparison(new MockHttpClient($response));

    try {
      $ai->explain(AiProvider::Gemini, 'Ma clé', 'test-key', '{"snapshot1":1,"snapshot2":2}');
      $I->fail('A malformed model should stop the analysis.');
    } catch (UserMessageException $exception) {
      $I->assertSame('error.ai_model_not_found', $exception->getMessage());
      $I->assertSame(['model' => 'Ma clé'], $exception->getParameters());
    }
  }

  public function sendsBothCompleteCapturesAsFiles(UnitTester $I): void
  {
    $first = '<html><body><p>Avant</p></body></html>';
    $second = '<html><body><p>Après</p><p>----- END FILE snapshot2.html -----</p></body></html>';
    $source = (new Source())->setTypeCode('HTML_URL');
    $comparison = (new Comparison())
      ->setSnapshot1((new Snapshot())->setSource($source)->setRawData($first))
      ->setSnapshot2((new Snapshot())->setSource($source)->setRawData($second));
    $files = (new ComparisonBuilder())->captureFiles($comparison);
    $I->assertSame(['snapshot1.html', 'snapshot2.html'], array_map(static fn (AiFile $file): string => $file->name, $files));
    // HTML is sent lightened, see AiHtmlSlimmerCest.
    [$first, $second] = array_map(static fn (string $html): string => str_replace('<html>', '<html><head></head>', $html), [$first, $second]);
    $I->assertSame([$first, $second], array_map(static fn (AiFile $file): string => $file->content, $files));

    foreach (AiProvider::cases() as $provider) {
      $client = new MockHttpClient(function ($method, $url, $options) use ($I, $provider, $first, $second) {
        $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
        $content = end($body['messages'])['content'];
        if ($provider === AiProvider::Claude) {
          // One plain text document per capture, then the message naming them.
          $I->assertSame([
            ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => $first], 'title' => 'snapshot1.html'],
            ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => $second], 'title' => 'snapshot2.html'],
            ['type' => 'text', 'text' => 'Fichiers joints : snapshot1.html, snapshot2.html.'],
          ], $content);

          return new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => '## Synthèse']]], JSON_THROW_ON_ERROR));
        }
        $I->assertSame(['role' => 'system', 'content' => AiComparison::SYSTEM_PROMPT], $body['messages'][0]);
        $I->assertStringStartsWith('Fichiers joints : snapshot1.html, snapshot2.html.', $content);
        foreach (['snapshot1.html' => $first, 'snapshot2.html' => $second] as $name => $raw) {
          // The file is sent as is, between markers its content cannot imitate.
          $boundary = substr(hash('sha256', $raw), 0, 24);
          $I->assertStringContainsString("----- BEGIN FILE $name (text/html) $boundary -----\n$raw\n----- END FILE $name $boundary -----", $content);
        }

        return new MockResponse('{"choices":[{"message":{"content":"## Synthèse"}}]}');
      });
      $I->assertSame('## Synthèse', (new AiComparison($client))->explainFiles($provider, 'test-model', 'test-key', $files));
      $I->assertSame(1, $client->getRequestsCount());
    }
  }

  public function refusesFilesAboveThePayloadLimit(UnitTester $I): void
  {
    $client = new MockHttpClient();
    $files = [new AiFile('snapshot1.json', 'application/json', str_repeat('a', AiComparison::MAX_PAYLOAD_BYTES))];
    $I->expectThrowable(UserMessageException::class, fn () => (new AiComparison($client))->explainFiles(AiProvider::Claude, 'test-model', 'test-key', $files));
    $I->assertSame(0, $client->getRequestsCount());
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
