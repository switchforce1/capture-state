<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208120000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Store source group descriptions as rich text';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE source_group ALTER COLUMN description TYPE TEXT');
    $this->addSql(<<<'SQL'
      UPDATE source_group
      SET description = replace(replace(replace(replace(replace(replace(
        description, '&', '&amp;'), '<', '&lt;'), '>', '&gt;'),
        chr(13) || chr(10), '<br>'), chr(13), '<br>'), chr(10), '<br>')
      WHERE description IS NOT NULL
      SQL);
  }

  public function down(Schema $schema): void
  {
    $this->throwIrreversibleMigrationException('Rich text descriptions may exceed the original column length.');
  }
}
