<?php

namespace Tests\Functional\Builder;

use App\Entity\Comparison;
use App\Entity\User;
use App\Repository\AiComparisonAnalysisRepository;
use Doctrine\DBAL\DriverManager;
use Tests\Support\FunctionalTester;

final class AiComparisonAnalysisRepositoryCest
{
  public function keepsEveryAnalysisAndLetsOnlyTheAuthorDeleteIt(FunctionalTester $I): void
  {
    $db = DriverManager::getConnection([
      'driver' => 'pdo_pgsql', 'host' => getenv('POSTGRES_HOST'), 'dbname' => getenv('POSTGRES_DB'),
      'user' => getenv('POSTGRES_USER'), 'password' => getenv('POSTGRES_PASSWORD'),
    ]);
    try {
      // Temporary tables shadow the real ones for this connection only.
      $db->executeStatement('CREATE TEMP TABLE app_user (id INT PRIMARY KEY, email TEXT)');
      $db->executeStatement('CREATE TEMP TABLE ai_comparison_analysis (id SERIAL PRIMARY KEY, uuid UUID NOT NULL DEFAULT gen_random_uuid(), comparison_id INT NOT NULL, user_id INT, mode TEXT, provider TEXT, model TEXT, locale TEXT, markdown TEXT NOT NULL, created_at TIMESTAMP NOT NULL)');
      $db->executeStatement("INSERT INTO app_user VALUES (1, 'author@example.test'), (2, 'other@example.test')");
      $author = $this->user(1);
      $other = $this->user(2);
      $comparison = $this->comparison(7);
      $repository = new AiComparisonAnalysisRepository($db);

      $first = $repository->record($comparison, $author, AiComparisonAnalysisRepository::MODE_DIFF, 'openai', 'model-a', 'fr', '## Un');
      $db->executeStatement("UPDATE ai_comparison_analysis SET created_at = created_at - INTERVAL '1 day'");
      $second = $repository->record($comparison, $other, AiComparisonAnalysisRepository::MODE_CAPTURES, 'anthropic', 'model-b', 'en', '## Deux');
      $repository->record($this->comparison(8), $author, AiComparisonAnalysisRepository::MODE_DIFF, 'openai', 'model-a', 'fr', '## Autre');

      $history = $repository->listFor($comparison);
      $I->assertSame([$second, $first], array_column($history, 'id'));
      $I->assertSame(['other@example.test', 'author@example.test'], array_column($history, 'author'));
      $I->assertSame(['captures', 'diff'], array_column($history, 'mode'));
      $I->assertSame(2, $repository->countFor($comparison));

      $I->assertFalse($repository->delete($comparison, $other, $first));
      $I->assertFalse($repository->delete($this->comparison(8), $author, $first));
      $I->assertTrue($repository->delete($comparison, $author, $first));
      $I->assertSame([$second], array_column($repository->listFor($comparison), 'id'));
    } finally {
      $db->close();
    }
  }

  private function user(int $id): User
  {
    $user = new User("user$id@example.test");
    (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

    return $user;
  }

  private function comparison(int $id): Comparison
  {
    $comparison = new Comparison();
    (new \ReflectionProperty(Comparison::class, 'id'))->setValue($comparison, $id);

    return $comparison;
  }
}
