<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Roles in organizations and groups (viewer, editor, admin; editor for existing members, who could edit),
 * two-factor authentication (TOTP secret sealed like the sources' secrets, hashed backup codes) and the audit log.
 */
final class Version20270110100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Organization roles, two-factor authentication and audit log';
  }

  public function up(Schema $schema): void
  {
    foreach (['organization_member', 'team_member'] as $table) {
      $this->addSql("ALTER TABLE $table ADD role VARCHAR(16) DEFAULT 'editor' NOT NULL");
      $this->addSql("ALTER TABLE $table ADD CONSTRAINT {$table}_role CHECK (role IN ('viewer', 'editor', 'admin'))");
    }
    $this->addSql('ALTER TABLE app_user ADD totp_secret TEXT DEFAULT NULL');
    $this->addSql('ALTER TABLE app_user ADD totp_backup_codes JSON DEFAULT NULL');
    $this->addSql('CREATE TABLE audit_log (
      id BIGSERIAL PRIMARY KEY,
      created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
      actor_id INT DEFAULT NULL REFERENCES app_user (id) ON DELETE SET NULL,
      actor_email VARCHAR(180) DEFAULT NULL,
      via VARCHAR(10) NOT NULL,
      organization_id INT DEFAULT NULL REFERENCES organization (id) ON DELETE SET NULL,
      action VARCHAR(40) NOT NULL,
      subject_type VARCHAR(30) NOT NULL,
      subject_id BIGINT DEFAULT NULL,
      subject_label VARCHAR(255) DEFAULT NULL,
      changes JSON DEFAULT NULL
    )');
    $this->addSql('CREATE INDEX audit_log_organization_created ON audit_log (organization_id, created_at)');
    $this->addSql('CREATE INDEX audit_log_actor_created ON audit_log (actor_id, created_at)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE audit_log');
    $this->addSql('ALTER TABLE app_user DROP totp_secret');
    $this->addSql('ALTER TABLE app_user DROP totp_backup_codes');
    foreach (['organization_member', 'team_member'] as $table) {
      $this->addSql("ALTER TABLE $table DROP CONSTRAINT {$table}_role");
      $this->addSql("ALTER TABLE $table DROP role");
    }
  }
}
