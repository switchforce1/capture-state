<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207120000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Create accounts, organizations, teams and access assignments for capture data';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('CREATE TABLE app_user (id SERIAL PRIMARY KEY, email VARCHAR(180) NOT NULL UNIQUE, password VARCHAR(255) NOT NULL)');
    $this->addSql('CREATE TABLE organization (id SERIAL PRIMARY KEY, name VARCHAR(255) NOT NULL, owner_id INT NOT NULL REFERENCES app_user (id))');
    $this->addSql('CREATE INDEX organization_owner_idx ON organization (owner_id)');
    $this->addSql('CREATE TABLE team (id SERIAL PRIMARY KEY, name VARCHAR(255) NOT NULL, organization_id INT NOT NULL REFERENCES organization (id))');
    $this->addSql('CREATE INDEX team_organization_idx ON team (organization_id)');
    $this->addSql('CREATE TABLE team_member (team_id INT NOT NULL REFERENCES team (id) ON DELETE CASCADE, user_id INT NOT NULL REFERENCES app_user (id) ON DELETE CASCADE, PRIMARY KEY (team_id, user_id))');
    $this->addSql('CREATE INDEX team_member_user_idx ON team_member (user_id)');
    $this->addSql('ALTER TABLE source_group ADD owner_id INT REFERENCES app_user (id), ADD team_id INT REFERENCES team (id)');
    $this->addSql('CREATE INDEX source_group_owner_idx ON source_group (owner_id)');
    $this->addSql('CREATE INDEX source_group_team_idx ON source_group (team_id)');
    $this->addSql('ALTER TABLE tag ADD owner_id INT REFERENCES app_user (id)');
    $this->addSql('CREATE INDEX tag_owner_idx ON tag (owner_id)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE tag DROP owner_id');
    $this->addSql('ALTER TABLE source_group DROP owner_id, DROP team_id');
    $this->addSql('DROP TABLE team_member');
    $this->addSql('DROP TABLE team');
    $this->addSql('DROP TABLE organization');
    $this->addSql('DROP TABLE app_user');
  }
}
