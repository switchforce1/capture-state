<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Planifications comparant deux sources différentes';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE capture_schedule ADD compared_source_id INT DEFAULT NULL REFERENCES source(id) ON DELETE SET NULL');
    $this->addSql('CREATE INDEX capture_schedule_compared_source ON capture_schedule (compared_source_id)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql("UPDATE capture_schedule SET comparison_mode = 'none', ai_analysis = false WHERE comparison_mode = 'source'");
    $this->addSql('ALTER TABLE capture_schedule DROP compared_source_id');
  }
}
