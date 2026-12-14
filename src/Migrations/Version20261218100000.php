<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Questions posées à l’IA sur une comparaison';
  }

  public function up(Schema $schema): void
  {
    // The author is kept as NULL when the account is deleted, so the history stays complete.
    // in_scope is false for a question the AI refused as outside the comparison: its answer is the refusal.
    $this->addSql(<<<'SQL'
      CREATE TABLE ai_comparison_question (
        id SERIAL PRIMARY KEY,
        comparison_id INT NOT NULL REFERENCES comparison(id) ON DELETE CASCADE,
        user_id INT DEFAULT NULL REFERENCES app_user(id) ON DELETE SET NULL,
        question TEXT NOT NULL,
        in_scope BOOLEAN NOT NULL,
        provider VARCHAR(32) DEFAULT NULL,
        model VARCHAR(255) DEFAULT NULL,
        locale VARCHAR(5) DEFAULT NULL,
        markdown TEXT NOT NULL,
        created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
      )
      SQL);
    $this->addSql('CREATE INDEX ai_comparison_question_comparison ON ai_comparison_question(comparison_id, created_at)');
    $this->addSql('CREATE INDEX ai_comparison_question_user ON ai_comparison_question(user_id)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE ai_comparison_question');
  }
}
