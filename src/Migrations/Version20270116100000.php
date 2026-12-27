<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Several groups for each visibility and edit right, the one already chosen kept. */
final class Version20270116100000 extends AbstractMigration
{
  /** Join table => the table it belongs to, its former column. */
  private const array RELATIONS = [
    'source_group_team' => ['source_group', 'team_id'],
    'source_group_editing_team' => ['source_group', 'editing_team_id'],
    'source_visibility_team' => ['source', 'visibility_team_id'],
    'source_editing_team' => ['source', 'editing_team_id'],
    'snapshot_visibility_team' => ['snapshot', 'visibility_team_id'],
    'snapshot_editing_team' => ['snapshot', 'editing_team_id'],
    'scenario_visibility_team' => ['scenario', 'visibility_team_id'],
    'scenario_editing_team' => ['scenario', 'editing_team_id'],
  ];

  public function getDescription(): string
  {
    return 'Several groups for the visibility and edit right';
  }

  public function up(Schema $schema): void
  {
    foreach (self::RELATIONS as $join => [$table, $column]) {
      $this->addSql("CREATE TABLE $join ({$table}_id INT NOT NULL, team_id INT NOT NULL, PRIMARY KEY ({$table}_id, team_id))");
      $this->addSql("INSERT INTO $join ({$table}_id, team_id) SELECT id, $column FROM $table WHERE $column IS NOT NULL");
      $this->reference($join, $table.'_id', $table, 'CASCADE');
      // Without its groups, a collection would open to its whole organization: they cannot be deleted under it.
      $this->reference($join, 'team_id', 'team', $join === 'source_group_team' ? null : 'CASCADE');
      $this->addSql("ALTER TABLE $table DROP $column");
    }
  }

  public function down(Schema $schema): void
  {
    foreach (self::RELATIONS as $join => [$table]) {
      $this->abortIf(
        (bool) $this->connection->fetchOne("SELECT EXISTS (SELECT 1 FROM $join GROUP BY {$table}_id HAVING COUNT(*) > 1)"),
        "$join holds several groups for one element: only one can be kept.",
      );
    }
    foreach (self::RELATIONS as $join => [$table, $column]) {
      $this->addSql("ALTER TABLE $table ADD $column INT DEFAULT NULL");
      $this->addSql("UPDATE $table SET $column = held.team_id FROM $join held WHERE held.{$table}_id = $table.id");
      $this->reference($table, $column, 'team', $join === 'source_group_team' ? null : 'SET NULL');
      $this->addSql("DROP TABLE $join");
    }
  }

  /** With the names Doctrine gives. */
  private function reference(string $table, string $column, string $target, ?string $onDelete): void
  {
    $hash = strtoupper(dechex(crc32($table)).dechex(crc32($column)));
    $this->addSql("ALTER TABLE $table ADD CONSTRAINT FK_$hash FOREIGN KEY ($column) REFERENCES $target (id)".($onDelete === null ? '' : " ON DELETE $onDelete").' NOT DEFERRABLE');
    $this->addSql("CREATE INDEX IDX_$hash ON $table ($column)");
  }
}
