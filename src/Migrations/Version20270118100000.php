<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The organization and the environment each user works in; nothing chosen shows everything, as before. */
final class Version20270118100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Current organization and environment of each user';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('CREATE TABLE user_workspace (
      user_id INT NOT NULL PRIMARY KEY REFERENCES app_user (id) ON DELETE CASCADE,
      organization_id INT DEFAULT NULL REFERENCES organization (id) ON DELETE SET NULL,
      environment_id INT DEFAULT NULL REFERENCES environment (id) ON DELETE SET NULL
    )');
    $this->addSql('CREATE INDEX user_workspace_organization_idx ON user_workspace (organization_id)');
    $this->addSql('CREATE INDEX user_workspace_environment_idx ON user_workspace (environment_id)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE user_workspace');
  }
}
