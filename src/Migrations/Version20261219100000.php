<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Questions sur une capture refusées comme hors périmètre';
  }

  public function up(Schema $schema): void
  {
    // Questions asked before the scope check were answered: they stay in scope.
    $this->addSql('ALTER TABLE ai_snapshot_question ADD in_scope BOOLEAN DEFAULT TRUE NOT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE ai_snapshot_question DROP in_scope');
  }
}
