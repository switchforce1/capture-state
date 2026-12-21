<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The tokens of each AI call (table ai_usage, written by AiUsageRepository, outside the mapping),
 * and the monthly ceiling of a schedule's AI calls.
 */
final class Version20270108100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'AI usage per call and monthly token ceiling of schedules';
  }

  public function up(Schema $schema): void
  {
    $this->addSql(<<<'SQL'
      CREATE TABLE ai_usage (
        id BIGSERIAL PRIMARY KEY,
        user_id INT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
        connector_id INT DEFAULT NULL REFERENCES ai_connector(id) ON DELETE SET NULL,
        provider VARCHAR(20) NOT NULL,
        model VARCHAR(160) NOT NULL,
        feature VARCHAR(20) NOT NULL,
        schedule_id INT DEFAULT NULL REFERENCES capture_schedule(id) ON DELETE SET NULL,
        input_tokens INT NOT NULL DEFAULT 0,
        output_tokens INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
      )
      SQL);
    $this->addSql('CREATE INDEX ai_usage_user_created ON ai_usage (user_id, created_at)');
    $this->addSql('CREATE INDEX ai_usage_schedule_created ON ai_usage (schedule_id, created_at) WHERE schedule_id IS NOT NULL');
    $this->addSql('ALTER TABLE capture_schedule ADD ai_token_limit INT DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE ai_usage');
    $this->addSql('ALTER TABLE capture_schedule DROP ai_token_limit');
  }
}
