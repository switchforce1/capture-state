<?php

namespace Tests\Unit\Ai;

use App\Ai\AiCaptureQuestion;
use App\Ai\AiComparison;
use App\Ai\AiProvider;
use App\Builder\ComparisonBuilder;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Translation\UserMessageException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\UnitTester;

final class AiCaptureQuestionCest
{
  public function asksAQuestionWithTheCaptureAsFiles(UnitTester $I): void
  {
    $source = (new Source())->setLabel('Commandes')->setUrl('https://api.example.test/orders')->setMethod('GET');
    $snapshot = (new Snapshot())->setSource($source)->setRawData('{"orders":[{"id":1,"status":"late"}]}');
    $snapshot->setStatusCode(200);
    $snapshot->setResponseHeaders(['content-type' => ['application/json'], 'date' => ['Mon, 14 Dec 2026 08:00:00 GMT']]);

    $files = (new ComparisonBuilder())->snapshotFiles($snapshot);
    $I->assertSame(['capture.json', 'response.json'], array_map(static fn ($file): string => $file->name, $files));
    $I->assertSame('{"orders":[{"id":1,"status":"late"}]}', $files[0]->content);
    // Volatile headers are left out, as in comparisons.
    $I->assertSame(['status' => 200, 'headers' => ['content-type' => 'application/json']], json_decode($files[1]->content, true));

    $message = AiCaptureQuestion::message($snapshot, 'Quelles commandes sont en retard ?');
    $I->assertStringContainsString('Source : Commandes (GET https://api.example.test/orders)', $message);
    $I->assertStringEndsWith('Question : Quelles commandes sont en retard ?', $message);

    $client = new MockHttpClient(function ($method, $url, $options) use ($I) {
      $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
      $I->assertStringContainsString('Réponds en anglais', $body['system']);
      $content = $body['messages'][0]['content'];
      $I->assertSame(['capture.json', 'response.json'], array_column(array_slice($content, 0, 2), 'title'));
      $I->assertStringEndsWith('Question : Quelles commandes sont en retard ?', end($content)['text']);

      return new MockResponse(json_encode(['content' => [['type' => 'text', 'text' => "La commande `orders[0]` est en retard."]]], JSON_THROW_ON_ERROR));
    });
    $answer = (new AiCaptureQuestion(new AiComparison($client)))->ask(AiProvider::Claude, 'test-model', 'test-key', $message, $files, 'en');
    $I->assertSame('La commande `orders[0]` est en retard.', $answer);
  }

  public function sendsTheLatestExchangesOfTheConversation(UnitTester $I): void
  {
    $snapshot = (new Snapshot())->setSource((new Source())->setLabel('Commandes')->setUrl('https://api.example.test/orders'))->setRawData('{}');
    $conversation = [];
    for ($i = 1; $i <= AiCaptureQuestion::CONTEXT_EXCHANGES + 2; $i++) {
      $conversation[] = ['question' => "Question $i\nsur deux lignes", 'markdown' => $i === AiCaptureQuestion::CONTEXT_EXCHANGES + 2 ? str_repeat('a', 3500) : "Réponse $i"];
    }
    $message = AiCaptureQuestion::message($snapshot, 'Et la suivante ?', $conversation);
    $I->assertStringContainsString("Échanges précédents :\n> Question : Question 3\n> sur deux lignes\nRéponse : Réponse 3", $message);
    $I->assertStringNotContainsString('Question 2', $message, 'Only the latest exchanges are sent.');
    $I->assertStringContainsString(str_repeat('a', 3000).' […]', $message);
    $I->assertStringNotContainsString(str_repeat('a', 3001), $message);
    $I->assertStringEndsWith("\nQuestion : Et la suivante ?", $message);
    $I->assertStringNotContainsString('Échanges précédents', AiCaptureQuestion::message($snapshot, 'Première ?'));
  }

  public function rejectsEmptyAndTooLongQuestions(UnitTester $I): void
  {
    $I->assertSame("Combien ?\nEt pourquoi ?", AiCaptureQuestion::question("  Combien ?\r\nEt pourquoi ?  "));
    foreach (['  ' => 'error.ai_question_required', str_repeat('a', AiCaptureQuestion::MAX_QUESTION_LENGTH + 1) => 'error.ai_question_too_long'] as $question => $key) {
      try {
        AiCaptureQuestion::question((string) $question);
        $I->fail('The question should be rejected.');
      } catch (UserMessageException $exception) {
        $I->assertSame($key, $exception->getMessage());
      }
    }
  }
}
