<?php

declare(strict_types=1);

namespace Tests\Unit\Scenario;

use App\Builder\SnapshotBuilder;
use App\Entity\Scenario;
use App\Entity\ScenarioRun;
use App\Entity\ScenarioStep;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\WebJourney;
use App\Environment\EnvironmentResolver;
use App\Factory\SnapshotFactory;
use App\Journey\JourneyTester;
use App\Repository\ScenarioRunRepository;
use App\Repository\WebJourneyRunRepository;
use App\Scenario\ScenarioExecutor;
use App\Scenario\StepExtractions;
use App\Translation\UserRuntimeException;
use Codeception\Stub;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Validator\Validation;
use Tests\Support\UnitTester;

final class StepExtractionsCest
{
  public function readsOneExtractionPerLine(UnitTester $I): void
  {
    [$capture, $problems] = StepExtractions::parse("token = data.access_token\n\n# a comment\nnext = header:Location\ncode=status\nid = content:items[0].id", ScenarioStep::KIND_CAPTURE);
    $I->assertSame([], $problems);
    $I->assertSame([
      ['name' => 'token', 'from' => 'content', 'path' => 'data.access_token'],
      ['name' => 'next', 'from' => 'header', 'path' => 'Location'],
      ['name' => 'code', 'from' => 'status', 'path' => null],
      ['name' => 'id', 'from' => 'content', 'path' => 'items[0].id'],
    ], $capture);
    $I->assertSame("token = data.access_token\nnext = header:Location\ncode = status\nid = items[0].id", StepExtractions::format($capture));

    [$journey, $problems] = StepExtractions::parse("token = text:#token\nlink = attr:a[data-x=\"1\"]@href\nfield = value:input[name=id]\npage = url", ScenarioStep::KIND_JOURNEY);
    $I->assertSame([], $problems);
    $I->assertSame(['text', 'attr', 'value', 'url'], array_column($journey, 'from'));
    $I->assertSame('a[data-x="1"]@href', $journey[1]['path']);

    [, $problems] = StepExtractions::parse("no equals\ntoken = data.a\nlink = url\nLINK = url\nlink = text:", ScenarioStep::KIND_JOURNEY);
    $I->assertSame([
      ['key' => 'scenario.error.extraction_invalid', 'line' => 1],
      ['key' => 'scenario.error.extraction_journey', 'line' => 2],
      ['key' => 'scenario.error.extraction_duplicate', 'line' => 4],
      ['key' => 'scenario.error.extraction_duplicate', 'line' => 5],
    ], $problems);
    [, $problems] = StepExtractions::parse("link = text:#a\nx = header:Bad Name", ScenarioStep::KIND_CAPTURE);
    $I->assertSame([['key' => 'scenario.error.extraction_capture', 'line' => 1], ['key' => 'scenario.error.extraction_capture', 'line' => 2]], $problems);
  }

  public function validatesTheNamesOfTheSteps(UnitTester $I): void
  {
    $messages = static function (Scenario $scenario): array {
      $found = [];
      foreach (Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($scenario->setName('Commande')->setSourceGroup(new SourceGroup())) as $violation) {
        $found[$violation->getPropertyPath()] = $violation->getMessageTemplate();
      }

      return $found;
    };
    $capture = static fn (?string $name, string $extractions = ''): ScenarioStep => new ScenarioStep()
      ->setKind(ScenarioStep::KIND_CAPTURE)->setSource(new Source())->setName($name)->setExtractionsText($extractions);

    $I->assertSame([
      'steps[0].name' => 'scenario.error.step_name_required',
      'steps[1].name' => 'scenario.error.step_name_invalid',
      'steps[3].name' => 'scenario.error.step_name_taken',
      'steps[4].extractionsText' => 'scenario.error.extraction_invalid',
    ], $messages(new Scenario()
      ->addStep($capture(null, 'token = data.token'))
      ->addStep($capture('a.b'))
      ->addStep($capture('login', 'token = data.token'))
      ->addStep($capture('Login'))
      ->addStep($capture('other', 'oops'))));

    $scenario = new Scenario()->addStep($capture(' login ', "token = data.token\nnext = header:Location"))->normalize();
    $step = $scenario->getSteps()->first();
    $I->assertSame('login', $step->getName());
    $I->assertSame(['steps.login.token', 'steps.login.next'], $step->getVariables());
  }

  public function handsValuesOnToTheNextSteps(UnitTester $I): void
  {
    $token = 'tok-3f9a1c7e';
    $scenario = new Scenario()
      ->setOnFailure(Scenario::ON_FAILURE_CONTINUE)
      ->addStep(new ScenarioStep()->setKind(ScenarioStep::KIND_CAPTURE)->setName('login')
        ->setExtractionsText("token = access_token\nnext = header:Location\ncode = status")
        ->setSource(new Source()->setLabel('Login')->setUrl('https://shop.test/login')->setMethod('POST')))
      ->addStep(new ScenarioStep()->setKind(ScenarioStep::KIND_CAPTURE)->setName('orders')
        ->setExtractionsText('first = items[0].id')
        ->setSource(new Source()->setLabel('Orders')->setUrl('https://shop.test{{steps.login.next}}')
          ->setHeaders('{"Authorization": "Bearer {{steps.login.token}}"}')))
      ->addStep(new ScenarioStep()->setKind(ScenarioStep::KIND_CAPTURE)->setName('missing')
        ->setExtractionsText('id = data.nope')
        ->setSource(new Source()->setLabel('Order')->setUrl('https://shop.test/orders/{{steps.orders.first}}')))
      ->addStep(new ScenarioStep()->setKind(ScenarioStep::KIND_CAPTURE)
        ->setSource(new Source()->setLabel('Unknown')->setUrl('https://shop.test/{{steps.missing.id}}')))
      ->normalize();
    $sent = [];
    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent, $token): MockResponse {
      $sent[] = [$url, $options['headers']];

      return match (true) {
        str_ends_with($url, '/login') => new MockResponse(json_encode(['access_token' => $token]), ['http_code' => 201, 'response_headers' => ['Content-Type: application/json', 'Location: /orders']]),
        str_ends_with($url, '/orders') => new MockResponse('{"items": [{"id": 42}]}', ['response_headers' => ['Content-Type: application/json']]),
        default => new MockResponse('{}', ['response_headers' => ['Content-Type: application/json']]),
      };
    });
    $run = new ScenarioRun($scenario, null, new \DateTimeImmutable());
    $this->executor(new SnapshotBuilder($client, new SnapshotFactory()))->execute($run);

    $I->assertSame(['https://shop.test/login', 'https://shop.test/orders', 'https://shop.test/orders/42'], array_column($sent, 0));
    $I->assertContains('Authorization: Bearer '.$token, $sent[1][1]);
    $steps = $run->getSteps();
    $I->assertSame(['passed', 'passed', 'failed', 'error'], array_column($steps, 'status'));
    $I->assertSame([['steps.login.token', 'steps.login.next', 'steps.login.code'], ['steps.orders.first'], [], []], array_column($steps, 'values'));
    $I->assertStringContainsString('scenario.error.value_missing', (string) $steps[2]['message']);
    $I->assertStringContainsString('scenario.error.unknown_value', (string) $steps[3]['message']);
    // Names only: the values themselves are never recorded.
    $I->assertStringNotContainsString($token, json_encode($steps, JSON_THROW_ON_ERROR));
  }

  public function refusesAValueNoStepHandedOn(UnitTester $I): void
  {
    $source = new Source()->setLabel('Orders')->setUrl('https://shop.test/{{steps.login.token}}');
    try {
      new EnvironmentResolver()->request($source);
      $I->fail('A value no step handed on must be refused.');
    } catch (UserRuntimeException $exception) {
      $I->assertSame('scenario.error.unknown_value', $exception->getMessage());
      $I->assertSame(['variable' => 'steps.login.token', 'name' => 'Orders'], $exception->getParameters());
    }
    $request = new EnvironmentResolver()->request($source, null, ['steps.login.token' => 'abc123']);
    $I->assertSame('https://shop.test/abc123', $request->url);
    $I->assertSame('failed for https://shop.test/{{steps.login.token}}', EnvironmentResolver::mask('failed for https://shop.test/abc123', null, $request->handed));
  }

  public function readsTheValuesAJourneyHandsOn(UnitTester $I): void
  {
    [$values, $missing] = StepExtractions::fromJourney('login', [
      ['name' => 'token', 'from' => 'text', 'path' => '#token'],
      ['name' => 'link', 'from' => 'url', 'path' => null],
    ], ['token' => 'abc', 'kept' => 7, 'bad name' => 'x']);
    $I->assertSame(['steps.login.token' => 'abc', 'steps.login.kept' => '7'], $values);
    $I->assertSame(['steps.login.link'], $missing);
    $I->assertSame([], new ScenarioStep()->setJourney(new WebJourney())->setExtractionsText('a = url')->getVariables());
  }

  private function executor(SnapshotBuilder $snapshotBuilder): ScenarioExecutor
  {
    return new ScenarioExecutor(
      Stub::makeEmpty(EntityManagerInterface::class, ['isOpen' => true]),
      Stub::make(ScenarioRunRepository::class, ['prune' => null]),
      Stub::make(WebJourneyRunRepository::class, ['hasActive' => false]),
      new \ReflectionClass(JourneyTester::class)->newInstanceWithoutConstructor(),
      $snapshotBuilder,
      new MockClock(),
      new NullLogger(),
      new IdentityTranslator(),
    );
  }
}
