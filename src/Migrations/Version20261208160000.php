<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208160000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Connecteurs IA personnels avec clés chiffrées';
  }

  public function up(Schema $schema): void
  {
    $this->addSql("ALTER TABLE app_user ADD ai_connectors JSON DEFAULT '{}' NOT NULL");
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE app_user DROP ai_connectors');
  }
}
