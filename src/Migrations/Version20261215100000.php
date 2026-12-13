<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Code HTTP et en-têtes de réponse des captures';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE snapshot ADD status_code SMALLINT DEFAULT NULL');
    $this->addSql('ALTER TABLE snapshot ADD response_headers JSON DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE snapshot DROP status_code, DROP response_headers');
  }
}
