<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use App\Ai\AiCheckSuggester;
use App\Ai\AiComparison;
use App\Ai\AiProvider;
use App\Builder\ComparisonBuilder;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Translation\UserMessageException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\UnitTester;

final class AiCheckSuggesterCest
{
  private const RAW = '{"orders":[{"id":1,"status":"late","total":42.5}],"count":1}';

  public function keepsOnlyValidRulesThatPassOnTheCapture(UnitTester $I): void
  {
    $answer = "Voici les règles :\n```json\n".json_encode(['rules' => [
      ['kind' => 'path', 'target' => 'status', 'operator' => 'equals', 'value' => 200, 'reason' => "Le service   répond.\n"],
      ['kind' => 'path', 'target' => 'content', 'path' => 'orders[0].id', 'operator' => 'exists', 'reason' => 'Chaque commande a un identifiant.'],
      ['kind' => 'path', 'target' => 'content', 'path' => 'count', 'operator' => 'gte', 'value' => '1'],
      // Same rule again: kept once.
      ['kind' => 'path', 'target' => 'status', 'operator' => 'equals', 'value' => '200'],
      // False on the capture: the AI misread it.
      ['kind' => 'path', 'target' => 'content', 'path' => 'orders[0].status', 'operator' => 'equals', 'value' => 'shipped'],
      // Not deterministic, or not a rule at all.
      ['kind' => 'js', 'value' => 'return true;'],
      ['kind' => 'ai', 'value' => 'Les commandes sont cohérentes.'],
      ['kind' => 'path', 'target' => 'content', 'operator' => 'exists'],
      ['kind' => 'path', 'target' => 'content', 'path' => 'count', 'operator' => 'gte', 'value' => 'beaucoup'],
      'texte',
      ['kind' => 'schema', 'value' => ['type' => 'object', 'required' => ['orders', 'count']], 'reason' => 'Structure.'],
      ['kind' => 'path', 'target' => 'header', 'path' => 'content-type', 'operator' => 'contains', 'value' => 'json'],
    ]])."\n```";
    $sent = null;
    $client = new MockHttpClient(function ($method, $url, $options) use (&$sent, $answer) {
      $sent = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);

      return new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => $answer]]], JSON_THROW_ON_ERROR));
    });
    $snapshot = $this->snapshot();

    $suggestions = (new AiCheckSuggester(new AiComparison($client)))
      ->suggest(AiProvider::Claude, 'model', 'key', $snapshot, (new ComparisonBuilder())->snapshotFiles($snapshot), 'fr');

    $I->assertCount(AiCheckSuggester::MAX, $suggestions);
    $I->assertSame(['kind' => 'path', 'target' => 'status', 'path' => null, 'operator' => 'equals', 'value' => '200', 'connector' => null], $suggestions[0]['rule']);
    $I->assertSame('Le service répond.', $suggestions[0]['reason']);
    $I->assertSame('orders[0].id', $suggestions[1]['rule']['path']);
    $I->assertSame('count', $suggestions[2]['rule']['path']);
    $I->assertSame('schema', $suggestions[3]['rule']['kind']);
    $I->assertSame(['type' => 'object', 'required' => ['orders', 'count']], json_decode($suggestions[3]['rule']['value'], true));
    $I->assertSame('header', $suggestions[4]['rule']['target']);

    // What the chatbot sends: the capture as files and the description of the source, not its request configuration.
    $content = $sent['messages'][0]['content'];
    $I->assertSame(['capture.json', 'response.json'], array_column(array_slice($content, 0, 2), 'title'));
    $text = end($content)['text'];
    $I->assertStringContainsString('Source : Commandes (GET https://api.example.test/orders)', $text);
    $I->assertStringNotContainsString('secret-token', json_encode($sent));
    $I->assertStringContainsString('{"rules": [ ... ]}', $sent['system']);
  }

  public function refusesAnAnswerWithoutUsableRules(UnitTester $I): void
  {
    foreach (['Je ne peux pas.', '{"rules": "aucune"}', '{"rules": [{"kind": "js", "value": "return 1"}]}'] as $answer) {
      $client = new MockHttpClient(new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => $answer]]], JSON_THROW_ON_ERROR)));
      $snapshot = $this->snapshot();
      $I->expectThrowable(
        new UserMessageException('check_suggestion.error.none'),
        fn () => (new AiCheckSuggester(new AiComparison($client)))->suggest(AiProvider::Claude, 'm', 'k', $snapshot, [], 'fr'),
      );
    }
  }

  private function snapshot(): Snapshot
  {
    $source = (new Source())->setLabel('Commandes')->setUrl('https://api.example.test/orders')->setMethod('GET')
      ->setHeaders('{"Authorization":"Bearer secret-token"}');
    $snapshot = (new Snapshot())->setSource($source)->setRawData(self::RAW)->setData(json_decode(self::RAW, true));
    $snapshot->setStatusCode(200);
    $snapshot->setResponseHeaders(['content-type' => ['application/json']]);

    return $snapshot;
  }
}
