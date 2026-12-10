<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209160000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Ajouter la date de création des sources pour le filtrage';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE source ADD created_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE source DROP COLUMN created_at');
  }
}
