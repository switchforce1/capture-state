<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213200000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Planifier une source seule et choisir la capture de référence';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE capture_schedule ALTER source_group_id DROP NOT NULL');
    $this->addSql("ALTER TABLE capture_schedule ADD target_type VARCHAR(16) DEFAULT 'collection' NOT NULL");
    $this->addSql('ALTER TABLE capture_schedule ALTER target_type DROP DEFAULT');
    $this->addSql('ALTER TABLE capture_schedule ADD source_id INT DEFAULT NULL REFERENCES source(id) ON DELETE CASCADE');
    $this->addSql("ALTER TABLE capture_schedule ADD comparison_mode VARCHAR(16) DEFAULT 'none' NOT NULL");
    $this->addSql("UPDATE capture_schedule SET comparison_mode = 'previous' WHERE compare_with_previous");
    $this->addSql('ALTER TABLE capture_schedule ALTER comparison_mode DROP DEFAULT');
    $this->addSql('ALTER TABLE capture_schedule DROP compare_with_previous');
    $this->addSql('ALTER TABLE capture_schedule ADD reference_group_snapshot_id INT DEFAULT NULL REFERENCES source_group_snapshot(id) ON DELETE SET NULL');
    $this->addSql('ALTER TABLE capture_schedule ADD reference_snapshot_id INT DEFAULT NULL REFERENCES snapshot(id) ON DELETE SET NULL');
    $this->addSql('ALTER TABLE capture_schedule ADD last_snapshot_id INT DEFAULT NULL REFERENCES snapshot(id) ON DELETE SET NULL');
    $this->addSql('ALTER TABLE capture_schedule_run ADD snapshot_id INT DEFAULT NULL REFERENCES snapshot(id) ON DELETE SET NULL');
    $this->addSql('ALTER TABLE capture_schedule_run ADD comparison_id INT DEFAULT NULL REFERENCES comparison(id) ON DELETE SET NULL');
    $this->addSql('CREATE INDEX capture_schedule_source ON capture_schedule (source_id)');
    $this->addSql('CREATE INDEX capture_schedule_reference_group ON capture_schedule (reference_group_snapshot_id)');
    $this->addSql('CREATE INDEX capture_schedule_reference ON capture_schedule (reference_snapshot_id)');
    $this->addSql('CREATE INDEX capture_schedule_last_snapshot ON capture_schedule (last_snapshot_id)');
    $this->addSql('CREATE INDEX capture_schedule_run_source_snapshot ON capture_schedule_run (snapshot_id)');
    $this->addSql('CREATE INDEX capture_schedule_run_source_comparison ON capture_schedule_run (comparison_id)');
  }

  public function down(Schema $schema): void
  {
    // Schedules of a single source do not exist in the previous schema.
    $this->addSql("DELETE FROM capture_schedule WHERE target_type = 'source'");
    $this->addSql('ALTER TABLE capture_schedule_run DROP snapshot_id, DROP comparison_id');
    $this->addSql("ALTER TABLE capture_schedule ADD compare_with_previous BOOLEAN DEFAULT 'false' NOT NULL");
    $this->addSql("UPDATE capture_schedule SET compare_with_previous = true WHERE comparison_mode = 'previous'");
    $this->addSql('ALTER TABLE capture_schedule ALTER compare_with_previous DROP DEFAULT');
    $this->addSql('ALTER TABLE capture_schedule DROP target_type, DROP source_id, DROP comparison_mode, DROP reference_group_snapshot_id, DROP reference_snapshot_id, DROP last_snapshot_id');
    $this->addSql('ALTER TABLE capture_schedule ALTER source_group_id SET NOT NULL');
  }
}
