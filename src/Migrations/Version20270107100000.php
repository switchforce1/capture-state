<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A journey in plain language converted to JavaScript keeps its description, and may let
 * the AI repair an action whose element is no longer found.
 */
final class Version20270107100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Self-repair of web journeys converted to JavaScript';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE web_journey ADD self_heal BOOLEAN DEFAULT false NOT NULL');
    $this->addSql('ALTER TABLE web_journey ADD goal TEXT DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE web_journey DROP self_heal');
    $this->addSql('ALTER TABLE web_journey DROP goal');
  }
}
