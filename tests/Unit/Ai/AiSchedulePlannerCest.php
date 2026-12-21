<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use App\Ai\AiSchedulePlanner;
use App\Translation\UserMessageException;
use Tests\Support\UnitTester;

final class AiSchedulePlannerCest
{
  private const INVENTORY = [
    'sources' => [7 => ['label' => 'Produits', 'method' => 'GET', 'url' => 'https://recette.example.test/products', 'type' => 'JSON_URL', 'collection' => 'Boutique']],
    'collections' => [3 => 'Boutique'],
    'environments' => [5 => 'recette'],
    'channels' => [9 => ['name' => 'Équipe', 'type' => 'slack']],
  ];

  public function acceptsAPlanWithinTheSchemaAndTheUsersLists(UnitTester $I): void
  {
    $plan = AiSchedulePlanner::validate("```json\n".json_encode($this->answer())."\n```", self::INVENTORY, 'Europe/Paris');

    $I->assertSame('Prix des produits', $plan['name']);
    $I->assertSame(['source', 7], [$plan['target_type'], $plan['target_id']]);
    $I->assertSame(5, $plan['environment_id']);
    $I->assertSame('0 8 * * *', $plan['cron']);
    $I->assertSame('Europe/Paris', $plan['timezone']);
    $I->assertSame([9], $plan['channel_ids']);
    $I->assertSame(['kind' => 'path', 'target' => 'content', 'path' => 'items[*].price', 'operator' => 'gte', 'value' => '0.01', 'connector' => null], $plan['checks'][0]);
    $I->assertSame('schema', $plan['checks'][1]['kind']);
    $I->assertSame([], $plan['warnings']);
  }

  public function refusesWhatTheClosedSchemaDoesNotAllow(UnitTester $I): void
  {
    $cases = [
      'not JSON' => 'Je prépare cela tout de suite.',
      'extra field' => json_encode($this->answer(['script' => 'rm -rf /'])),
      'unknown target type' => json_encode($this->answer(['target' => ['type' => 'journey', 'id' => 7]])),
      'unknown notification' => json_encode($this->answer(['notify' => 'sms'])),
      'JavaScript rule' => json_encode($this->answer(['checks' => [['kind' => 'js', 'value' => 'return true']]])),
      'extra field in a rule' => json_encode($this->answer(['checks' => [['kind' => 'path', 'target' => 'status', 'operator' => 'equals', 'value' => '200', 'connector' => 1]]])),
      'missing field' => json_encode(array_diff_key($this->answer(), ['checks' => true])),
    ];
    foreach ($cases as $case => $answer) {
      try {
        AiSchedulePlanner::validate($answer, self::INVENTORY, 'Europe/Paris');
        $I->fail("Accepted: $case");
      } catch (UserMessageException $exception) {
        $I->assertSame('schedule_plan.error.unreadable', $exception->getMessage(), $case);
      }
    }
  }

  public function dropsWhatTheUserCannotChooseWithAWarning(UnitTester $I): void
  {
    $plan = AiSchedulePlanner::validate(json_encode($this->answer([
      'environment_id' => 99,
      'cron' => '*/5 * * * *',
      'timezone' => 'Mars/Olympus',
      'channel_ids' => [9, 42],
      'checks' => [
        ['kind' => 'path', 'target' => 'content', 'operator' => 'exists'],
        ['kind' => 'path', 'target' => 'duration', 'operator' => 'lte', 'value' => 800],
        ['kind' => 'path', 'target' => 'duration', 'operator' => 'lte', 'value' => '800'],
      ],
    ])), self::INVENTORY, 'Europe/Paris');

    $I->assertNull($plan['environment_id']);
    $I->assertNull($plan['cron']);
    $I->assertSame('Europe/Paris', $plan['timezone']);
    $I->assertSame([9], $plan['channel_ids']);
    $I->assertCount(1, $plan['checks'], 'The invalid rule is dropped, the same rule kept once.');
    $I->assertSame('800', $plan['checks'][0]['value']);
    $I->assertSame([
      'schedule_plan.warning.environment',
      'schedule_plan.warning.cron_too_often',
      'schedule_plan.warning.timezone',
      'schedule_plan.warning.channels',
      'schedule_plan.warning.check',
    ], $plan['warnings']);
  }

  public function needsATargetOrASourceToCreate(UnitTester $I): void
  {
    // An id that is not the user's: as if nothing matched.
    $I->expectThrowable(
      new UserMessageException('schedule_plan.error.no_target'),
      fn () => AiSchedulePlanner::validate(json_encode($this->answer(['target' => ['type' => 'collection', 'id' => 7]])), self::INVENTORY, 'Europe/Paris'),
    );

    $plan = AiSchedulePlanner::validate(json_encode($this->answer([
      'target' => null,
      'new_source' => ['label' => 'Stocks', 'url' => 'https://api.example.test/stocks', 'type' => 'JSON_URL'],
    ])), self::INVENTORY, 'Europe/Paris');
    $I->assertNull($plan['target_type']);
    $I->assertSame('https://api.example.test/stocks', $plan['new_source']['url']);

    // Only an http(s) address is offered to create.
    $I->expectThrowable(
      new UserMessageException('schedule_plan.error.no_target'),
      fn () => AiSchedulePlanner::validate(json_encode($this->answer([
        'target' => null,
        'new_source' => ['label' => 'Fichier', 'url' => 'file:///etc/passwd', 'type' => 'JSON_URL'],
      ])), self::INVENTORY, 'Europe/Paris'),
    );
  }

  public function sendsNamesOnly(UnitTester $I): void
  {
    $message = AiSchedulePlanner::message('Surveille les prix', self::INVENTORY, new \DateTimeImmutable('2026-12-21 10:00', new \DateTimeZone('Europe/Paris')), 'Europe/Paris');

    $I->assertStringStartsWith('Demande : Surveille les prix', $message);
    $I->assertStringContainsString('- 7 : Produits (GET https://recette.example.test/products, JSON_URL, collection Boutique)', $message);
    $I->assertStringContainsString('- 5 : recette', $message);
    $I->assertStringContainsString('- 9 : Équipe (slack)', $message);
    $I->assertSame(['request_required', 'request_too_long'], [
      $this->error(static fn () => AiSchedulePlanner::request("  \n ")),
      $this->error(static fn () => AiSchedulePlanner::request(str_repeat('a', AiSchedulePlanner::MAX_REQUEST_LENGTH + 1))),
    ]);
  }

  /** @return array<string, mixed> */
  private function answer(array $changes = []): array
  {
    return array_replace([
      'name' => 'Prix des produits',
      'target' => ['type' => 'source', 'id' => 7],
      'new_source' => null,
      'environment_id' => 5,
      'cron' => '0 8 * * *',
      'timezone' => null,
      'compare' => 'none',
      'notify' => 'problems',
      'channel_ids' => [9],
      'checks' => [
        ['kind' => 'path', 'target' => 'content', 'path' => 'items[*].price', 'operator' => 'gte', 'value' => 0.01],
        ['kind' => 'schema', 'value' => ['type' => 'object', 'required' => ['items']]],
      ],
      'explanation' => 'Capture la source Produits en recette chaque matin.',
    ], $changes);
  }

  private function error(\Closure $call): string
  {
    try {
      $call();
    } catch (UserMessageException $exception) {
      return substr($exception->getMessage(), strlen('schedule_plan.error.'));
    }

    return '';
  }
}
