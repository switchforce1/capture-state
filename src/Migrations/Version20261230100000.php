<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Comparison rules of collections and sources (ignored paths, tolerances, lists
 * without order), differences they set aside, and changed comparisons of a run.
 */
final class Version20261230100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Comparison rules on collections and sources, ignored differences, changed comparisons of schedule runs';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE source_group ADD comparison_rules JSON DEFAULT NULL');
    $this->addSql('ALTER TABLE source ADD comparison_rules JSON DEFAULT NULL');
    $this->addSql('ALTER TABLE comparison ADD ignored_differences INT DEFAULT NULL');
    $this->addSql('ALTER TABLE capture_schedule_run ADD changed_comparisons INT DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE capture_schedule_run DROP changed_comparisons');
    $this->addSql('ALTER TABLE comparison DROP ignored_differences');
    $this->addSql('ALTER TABLE source DROP comparison_rules');
    $this->addSql('ALTER TABLE source_group DROP comparison_rules');
  }
}
