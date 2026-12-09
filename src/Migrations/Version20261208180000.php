<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208180000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Enregistrer les analyses IA des comparaisons au format Markdown';
  }

  public function up(Schema $schema): void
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
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE ai_comparison_report');
  }
}
