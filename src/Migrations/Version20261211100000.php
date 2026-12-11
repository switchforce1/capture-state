<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Historiser toutes les analyses IA des comparaisons';
  }

  public function up(Schema $schema): void
  {
    // The author is kept as NULL when the account is deleted, so the history stays complete.
    $this->addSql(<<<'SQL'
      CREATE TABLE ai_comparison_analysis (
        id SERIAL PRIMARY KEY,
        comparison_id INT NOT NULL REFERENCES comparison(id) ON DELETE CASCADE,
        user_id INT DEFAULT NULL REFERENCES app_user(id) ON DELETE SET NULL,
        mode VARCHAR(16) DEFAULT NULL,
        provider VARCHAR(32) DEFAULT NULL,
        model VARCHAR(255) DEFAULT NULL,
        locale VARCHAR(5) DEFAULT NULL,
        markdown TEXT NOT NULL,
        created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
      )
      SQL);
    $this->addSql('CREATE INDEX ai_comparison_analysis_comparison ON ai_comparison_analysis(comparison_id, created_at)');
    $this->addSql('CREATE INDEX ai_comparison_analysis_user ON ai_comparison_analysis(user_id)');
    // The analyses saved until now start the history; their mode and provider were not recorded.
    $this->addSql(<<<'SQL'
      INSERT INTO ai_comparison_analysis (comparison_id, user_id, markdown, created_at)
      SELECT comparison_id, user_id, markdown, saved_at FROM ai_comparison_report ORDER BY saved_at
      SQL);
    $this->addSql('DROP TABLE ai_comparison_report');
  }

  public function down(Schema $schema): void
  {
    $this->addSql(<<<'SQL'
      CREATE TABLE ai_comparison_report (
        comparison_id INT NOT NULL REFERENCES comparison(id) ON DELETE CASCADE,
        user_id INT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
        markdown TEXT NOT NULL,
        saved_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
        PRIMARY KEY (comparison_id, user_id)
      )
      SQL);
    $this->addSql('CREATE INDEX ai_comparison_report_user ON ai_comparison_report(user_id)');
    // Only the latest analysis of each author fits the previous model.
    $this->addSql(<<<'SQL'
      INSERT INTO ai_comparison_report (comparison_id, user_id, markdown, saved_at)
      SELECT DISTINCT ON (comparison_id, user_id) comparison_id, user_id, markdown, created_at
      FROM ai_comparison_analysis WHERE user_id IS NOT NULL
      ORDER BY comparison_id, user_id, created_at DESC, id DESC
      SQL);
    $this->addSql('DROP TABLE ai_comparison_analysis');
  }
}
