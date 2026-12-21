<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The breaking changes of a run's comparisons, which a pipeline may fail on (GET /api/v1/runs/{id}). */
final class Version20270109100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Breaking changes of schedule runs';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE capture_schedule_run ADD breaking_changes INT DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE capture_schedule_run DROP breaking_changes');
  }
}
