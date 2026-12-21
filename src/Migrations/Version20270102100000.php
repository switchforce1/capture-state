<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Scenario steps hand values on to the next ones: a name and extractions. */
final class Version20270102100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Scenario steps: name and extractions';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE scenario_step ADD name VARCHAR(24) DEFAULT NULL');
    $this->addSql("ALTER TABLE scenario_step ADD extractions JSON DEFAULT '[]' NOT NULL");
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE scenario_step DROP name');
    $this->addSql('ALTER TABLE scenario_step DROP extractions');
  }
}
