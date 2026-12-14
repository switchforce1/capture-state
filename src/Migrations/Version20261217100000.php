<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Questions posées à l’IA sur une capture';
  }

  public function up(Schema $schema): void
  {
    // The author is kept as NULL when the account is deleted, so the history stays complete.
    $this->addSql(<<<'SQL'
      CREATE TABLE ai_snapshot_question (
        id SERIAL PRIMARY KEY,
        snapshot_id INT NOT NULL REFERENCES snapshot(id) ON DELETE CASCADE,
        user_id INT DEFAULT NULL REFERENCES app_user(id) ON DELETE SET NULL,
        question TEXT NOT NULL,
        provider VARCHAR(32) DEFAULT NULL,
        model VARCHAR(255) DEFAULT NULL,
        locale VARCHAR(5) DEFAULT NULL,
        markdown TEXT NOT NULL,
        created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
      )
      SQL);
    $this->addSql('CREATE INDEX ai_snapshot_question_snapshot ON ai_snapshot_question(snapshot_id, created_at)');
    $this->addSql('CREATE INDEX ai_snapshot_question_user ON ai_snapshot_question(user_id)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE ai_snapshot_question');
  }
}
