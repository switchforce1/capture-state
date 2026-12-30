<?php

namespace Tests\Functional\Builder;

use App\Ai\AiProvider;
use App\Entity\User;
use App\Repository\AiConnectorRepository;
use Doctrine\DBAL\DriverManager;
use Tests\Support\FunctionalTester;

final class AiConnectorRepositoryCest
{
  public function managesIndependentKeysAndDefaults(FunctionalTester $I): void
  {
    $db = DriverManager::getConnection([
      'driver' => 'pdo_pgsql', 'host' => getenv('POSTGRES_HOST'), 'dbname' => getenv('POSTGRES_DB'),
      'user' => getenv('POSTGRES_USER'), 'password' => getenv('POSTGRES_PASSWORD'),
    ]);
    try {
      $db->executeStatement('CREATE TEMP TABLE app_user (id INT PRIMARY KEY)');
      $db->executeStatement('CREATE TEMP TABLE ai_connector (id SERIAL PRIMARY KEY, uuid UUID NOT NULL DEFAULT gen_random_uuid(), user_id INT, name TEXT, provider TEXT, model TEXT, sealed_key TEXT, enabled BOOLEAN, preferred BOOLEAN DEFAULT FALSE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
      $db->executeStatement('INSERT INTO app_user VALUES (1), (2)');
      $repo = new AiConnectorRepository($db);
      $user = new User('owner@example.test');
      $other = new User('other@example.test');
      $property = new \ReflectionProperty(User::class, 'id');
      $property->setValue($user, 1);
      $property->setValue($other, 2);
      $repo->save($user, 0, 'A', AiProvider::OpenAI, 'model', 'cipher1', true, false);
      $repo->save($user, 0, 'B', AiProvider::OpenAI, 'model', 'cipher2', true, true);
      [$first, $second] = array_keys($repo->listFor($user));
      $I->assertSame(1, (int) $repo->listFor($user)[$second]['preferred']);
      $I->assertNull($repo->activeKey($other, $second));
      $repo->save($user, $second, 'B', AiProvider::OpenAI, 'model', null, false, false);
      $I->assertNull($repo->activeKey($user, $second));
      $I->assertSame('cipher2', $repo->savedKey($user, $second)['sealed_key']);
      $I->assertNull($repo->savedKey($other, $second));
      $I->assertSame(1, (int) $repo->listFor($user)[$first]['preferred']);
      $repo->save($user, $second, 'B', AiProvider::OpenAI, 'model', null, true, false);
      $I->assertSame('cipher2', $repo->activeKey($user, $second)['sealed_key']);
    } finally {
      $db->close();
    }
  }
}
