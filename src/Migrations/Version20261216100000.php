<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Résultats des vérifications de chaque capture';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE snapshot ADD check_results JSON DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE snapshot DROP check_results');
  }
}
