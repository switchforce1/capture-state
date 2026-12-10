<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209150000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Enregistrer la date de création des nouveaux connecteurs IA';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE ai_connector ADD created_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    $this->addSql('ALTER TABLE ai_connector ALTER created_at SET DEFAULT CURRENT_TIMESTAMP');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE ai_connector DROP COLUMN created_at');
  }
}
