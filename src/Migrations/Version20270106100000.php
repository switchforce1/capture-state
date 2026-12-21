<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Response time and size of each capture, for the response time rules, the source's
 * timeline and the availability on the dashboard (by date of capture, hence the index).
 */
final class Version20270106100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Response time and size of captures';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE snapshot ADD duration_ms INT DEFAULT NULL');
    $this->addSql('ALTER TABLE snapshot ADD size INT DEFAULT NULL');
    // Outside the mapping, like snapshot_source_latest: the availability reads the last days only.
    $this->addSql('CREATE INDEX snapshot_created_at ON snapshot (created_at)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP INDEX snapshot_created_at');
    $this->addSql('ALTER TABLE snapshot DROP size');
    $this->addSql('ALTER TABLE snapshot DROP duration_ms');
  }
}
