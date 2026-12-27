<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Tags for an organization, a group or everyone; existing ones stay their owner's. */
final class Version20270117100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Shared tags';
  }

  public function up(Schema $schema): void
  {
    $this->addSql("ALTER TABLE tag ADD origin VARCHAR(20) DEFAULT 'member' NOT NULL, ADD organization_id INT DEFAULT NULL, ADD team_id INT DEFAULT NULL");
    foreach (['organization', 'team'] as $target) {
      // With the names Doctrine gives.
      $hash = strtoupper(dechex(crc32('tag')).dechex(crc32($target.'_id')));
      $this->addSql("ALTER TABLE tag ADD CONSTRAINT FK_$hash FOREIGN KEY ({$target}_id) REFERENCES $target (id) ON DELETE SET NULL NOT DEFERRABLE");
      $this->addSql("CREATE INDEX IDX_$hash ON tag ({$target}_id)");
    }
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE tag DROP origin, DROP organization_id, DROP team_id');
  }
}
