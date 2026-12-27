<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Accounts an administrator can disable; existing ones stay enabled. */
final class Version20270114100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Disabled accounts';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE app_user ADD enabled BOOLEAN DEFAULT true NOT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE app_user DROP enabled');
  }
}
