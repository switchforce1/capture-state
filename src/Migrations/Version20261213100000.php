<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Historiser les exécutions des planifications';
  }

  public function up(Schema $schema): void
  {
    // SERIAL keeps PostgreSQL 9.6 compatible: identity columns need version 10.
    $this->addSql(<<<'SQL'
      CREATE TABLE capture_schedule_run (
        id SERIAL PRIMARY KEY,
        schedule_id INT NOT NULL REFERENCES capture_schedule(id) ON DELETE CASCADE,
        manual BOOLEAN NOT NULL,
        status VARCHAR(16) NOT NULL,
        queued_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
        started_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
        finished_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
        message TEXT DEFAULT NULL,
        group_snapshot_id INT DEFAULT NULL REFERENCES source_group_snapshot(id) ON DELETE SET NULL,
        group_comparison_id INT DEFAULT NULL REFERENCES source_group_comparison(id) ON DELETE SET NULL
      )
      SQL);
    $this->addSql('CREATE INDEX capture_schedule_run_history ON capture_schedule_run (schedule_id, queued_at)');
    $this->addSql('CREATE INDEX capture_schedule_run_snapshot ON capture_schedule_run (group_snapshot_id)');
    $this->addSql('CREATE INDEX capture_schedule_run_comparison ON capture_schedule_run (group_comparison_id)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE capture_schedule_run');
  }
}
