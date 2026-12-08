<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208130000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Allow organization membership and source groups assigned directly to an organization';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('CREATE TABLE organization_member (organization_id INT NOT NULL REFERENCES organization (id) ON DELETE CASCADE, user_id INT NOT NULL REFERENCES app_user (id) ON DELETE CASCADE, PRIMARY KEY (organization_id, user_id))');
    $this->addSql('CREATE INDEX organization_member_user_idx ON organization_member (user_id)');
    $this->addSql('ALTER TABLE source_group ADD organization_id INT REFERENCES organization (id)');
    $this->addSql('CREATE INDEX source_group_organization_idx ON source_group (organization_id)');
    $this->addSql('UPDATE source_group SET organization_id = team.organization_id FROM team WHERE source_group.team_id = team.id');
    $this->addSql('ALTER TABLE team ADD CONSTRAINT team_id_organization_unique UNIQUE (id, organization_id)');
    $this->addSql('ALTER TABLE source_group ADD CONSTRAINT source_group_team_requires_organization CHECK (team_id IS NULL OR organization_id IS NOT NULL)');
    $this->addSql('ALTER TABLE source_group ADD CONSTRAINT source_group_team_organization_fk FOREIGN KEY (team_id, organization_id) REFERENCES team (id, organization_id)');
  }

  public function down(Schema $schema): void
  {
    $this->throwIrreversibleMigrationException('Direct organization memberships and assignments would be lost.');
  }
}
