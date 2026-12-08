<?php

namespace Tests\Unit\Ai;

use App\Ai\AiComparison;
use App\Ai\AiProvider;
use App\Ai\ConnectorVault;
use App\Entity\User;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\UnitTester;

final class AiComparisonCest
{
  public function defaultAlwaysBelongsToAnActiveConnector(UnitTester $I): void
  {
    $user = new User('example@example.test');
    $user->configureConnector('grok', 'model', 'sealed', true, false);
    $I->assertTrue($user->connectors()['grok']['default']);
    $user->configureConnector('claude', 'model', 'sealed', true, true);
    $I->assertFalse($user->connectors()['grok']['default']);
    $I->assertTrue($user->connectors()['claude']['default']);
    $user->configureConnector('claude', 'model', 'sealed', false, false);
    $I->assertTrue($user->connectors()['grok']['default']);
    $user->configureConnector('grok', 'model', 'sealed', false, false);
    $I->assertFalse($user->connectors()['grok']['default']);
  }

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
        if ($provider === AiProvider::Claude) {
          $I->assertArrayHasKey('system', $body);
          $I->assertArrayHasKey('x-api-key', $options['normalized_headers']);
          return new MockResponse('{"content":[{"type":"text","text":"Analyse"}]}');
        }
        $I->assertArrayHasKey('authorization', $options['normalized_headers']);
        return new MockResponse('{"choices":[{"message":{"content":"Analyse"}}]}');
      });
      $ai = new AiComparison($client);
      $I->assertSame('Analyse', $ai->explain($provider, 'test-model', 'test-key', $diff));
      $ai->explain($provider, 'test-model', 'test-key', '[]');
      $I->assertSame(1, $client->getRequestsCount());
    }
  }
}
