<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Parcours web : arrêt d’un test en cours à la demande';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE web_journey_run ADD stop_requested_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE web_journey_run DROP stop_requested_at');
  }
}
