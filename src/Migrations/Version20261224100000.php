<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Planifications de parcours web';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE capture_schedule ADD web_journey_id INT DEFAULT NULL REFERENCES web_journey(id) ON DELETE CASCADE');
    $this->addSql('CREATE INDEX capture_schedule_web_journey ON capture_schedule (web_journey_id)');
    $this->addSql('ALTER TABLE capture_schedule_run ADD journey_run_id INT DEFAULT NULL REFERENCES web_journey_run(id) ON DELETE SET NULL');
    $this->addSql('CREATE INDEX capture_schedule_run_journey_run ON capture_schedule_run (journey_run_id)');
    $this->addSql('ALTER TABLE web_journey_run ADD schedule_id INT DEFAULT NULL REFERENCES capture_schedule(id) ON DELETE SET NULL');
    $this->addSql('CREATE INDEX web_journey_run_schedule ON web_journey_run (schedule_id)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql("DELETE FROM capture_schedule WHERE target_type = 'journey'");
    $this->addSql('ALTER TABLE web_journey_run DROP schedule_id');
    $this->addSql('ALTER TABLE capture_schedule_run DROP journey_run_id');
    $this->addSql('ALTER TABLE capture_schedule DROP web_journey_id');
  }
}
