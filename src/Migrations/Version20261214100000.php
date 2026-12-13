<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Analyse IA et vérifications du contenu des planifications';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE capture_schedule ADD ai_analysis BOOLEAN DEFAULT false NOT NULL');
    $this->addSql("ALTER TABLE capture_schedule ADD ai_mode VARCHAR(16) DEFAULT 'diff' NOT NULL");
    $this->addSql('ALTER TABLE capture_schedule ADD ai_connector_id INT DEFAULT NULL REFERENCES ai_connector(id) ON DELETE SET NULL');
    $this->addSql("ALTER TABLE capture_schedule ADD ai_locale VARCHAR(5) DEFAULT 'fr' NOT NULL");
    $this->addSql("ALTER TABLE capture_schedule ADD checks JSON DEFAULT '[]' NOT NULL");
    foreach (['ai_analysis', 'ai_mode', 'ai_locale', 'checks'] as $column) {
      $this->addSql("ALTER TABLE capture_schedule ALTER $column DROP DEFAULT");
    }
    $this->addSql('CREATE INDEX capture_schedule_ai_connector ON capture_schedule (ai_connector_id)');
    $this->addSql('ALTER TABLE capture_schedule_run ADD check_results JSON DEFAULT NULL');
    $this->addSql('ALTER TABLE capture_schedule_run ADD ai_analyses INT DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE capture_schedule_run DROP check_results, DROP ai_analyses');
    $this->addSql('ALTER TABLE capture_schedule DROP ai_analysis, DROP ai_mode, DROP ai_connector_id, DROP ai_locale, DROP checks');
  }
}
