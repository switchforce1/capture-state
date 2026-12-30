<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A random UUID (v4) on every table, the public identifier of its rows (App\Entity\HasUuid). The ids stay
 * the primary keys. The default fills the existing rows, and those written through DBAL or by a worker still
 * on the previous code. Captures already had one, as text: it is kept, unless it is malformed or repeated.
 */
final class Version20270120100000 extends AbstractMigration
{
  private const array TABLES = [
    'ai_comparison_analysis', 'ai_comparison_question', 'ai_connector', 'ai_snapshot_question', 'ai_usage', 'api_token', 'app_user',
    'audit_log', 'capture_schedule', 'capture_schedule_run', 'comparison', 'environment', 'notification', 'notification_channel',
    'organization', 'scenario', 'scenario_run', 'scenario_step', 'source', 'source_folder', 'source_group',
    'source_group_comparison', 'source_group_snapshot', 'tag', 'team', 'url_rule', 'web_journey', 'web_journey_run',
  ];

  public function getDescription(): string
  {
    return 'UUID of every element, for URLs, links and the API';
  }

  public function up(Schema $schema): void
  {
    foreach (self::TABLES as $table) {
      $this->addSql("ALTER TABLE $table ADD uuid UUID DEFAULT gen_random_uuid() NOT NULL");
      $this->addSql("CREATE UNIQUE INDEX {$table}_uuid_unique ON $table (uuid)");
    }
    $this->addSql("UPDATE snapshot SET uuid = gen_random_uuid()::text
      WHERE uuid !~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
        OR EXISTS (SELECT 1 FROM snapshot older WHERE LOWER(older.uuid) = LOWER(snapshot.uuid) AND older.id < snapshot.id)");
    $this->addSql('ALTER TABLE snapshot ALTER uuid TYPE UUID USING uuid::uuid, ALTER uuid SET DEFAULT gen_random_uuid()');
    $this->addSql('CREATE UNIQUE INDEX snapshot_uuid_unique ON snapshot (uuid)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP INDEX snapshot_uuid_unique');
    $this->addSql('ALTER TABLE snapshot ALTER uuid DROP DEFAULT, ALTER uuid TYPE VARCHAR(255) USING uuid::text');
    foreach (self::TABLES as $table) {
      $this->addSql("ALTER TABLE $table DROP uuid");
    }
  }
}
