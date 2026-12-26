<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The Google account an application account signs in with, by its stable identifier. */
final class Version20270112100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Sign in with Google';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE app_user ADD google_id VARCHAR(255) DEFAULT NULL');
    $this->addSql('CREATE UNIQUE INDEX app_user_google_id ON app_user (google_id)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP INDEX app_user_google_id');
    $this->addSql('ALTER TABLE app_user DROP google_id');
  }
}
