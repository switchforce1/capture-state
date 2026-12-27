<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Who sees and edits collections, sources, captures and scenarios. Existing ones inherit, so nothing
 * changes for anyone; without an owner, a source or a capture is its collection's owner's.
 */
final class Version20270115100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Visibility and edit right of collections, sources, captures and scenarios';
  }

  public function up(Schema $schema): void
  {
    foreach (['source_group', 'source', 'snapshot', 'scenario'] as $table) {
      $this->addSql("ALTER TABLE $table ADD editing VARCHAR(16) DEFAULT 'inherit' NOT NULL, ADD editing_team_id INT DEFAULT NULL");
      $this->reference($table, 'editing_team_id', 'team');
      if ($table !== 'source_group') {
        $this->addSql("ALTER TABLE $table ADD visibility VARCHAR(16) DEFAULT 'inherit' NOT NULL, ADD visibility_team_id INT DEFAULT NULL");
        $this->reference($table, 'visibility_team_id', 'team');
      }
    }
    foreach (['source', 'snapshot'] as $table) {
      $this->addSql("ALTER TABLE $table ADD owner_id INT DEFAULT NULL");
      $this->reference($table, 'owner_id', 'app_user');
    }
  }

  public function down(Schema $schema): void
  {
    // Never open what was restricted.
    $this->abortIf(
      (bool) $this->connection->fetchOne("SELECT EXISTS (SELECT 1 FROM source WHERE visibility <> 'inherit') OR EXISTS (SELECT 1 FROM snapshot WHERE visibility <> 'inherit') OR EXISTS (SELECT 1 FROM scenario WHERE visibility <> 'inherit')"),
      'Some sources, captures or scenarios are restricted: they would become visible to everyone who sees their collection.',
    );
    foreach (['source_group', 'source', 'snapshot', 'scenario'] as $table) {
      $this->addSql("ALTER TABLE $table DROP editing, DROP editing_team_id".($table === 'source_group' ? '' : ', DROP visibility, DROP visibility_team_id'));
    }
    foreach (['source', 'snapshot'] as $table) {
      $this->addSql("ALTER TABLE $table DROP owner_id");
    }
  }

  /** With the names Doctrine gives. */
  private function reference(string $table, string $column, string $target): void
  {
    $hash = strtoupper(substr(dechex(crc32($table)).dechex(crc32($column)), 0, 26));
    $this->addSql("ALTER TABLE $table ADD CONSTRAINT FK_$hash FOREIGN KEY ($column) REFERENCES $target (id) ON DELETE SET NULL NOT DEFERRABLE");
    $this->addSql("CREATE INDEX IDX_$hash ON $table ($column)");
  }
}
