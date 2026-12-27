<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Application administrators, and in the audit log the one signed in as the user who acts. */
final class Version20270113100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Application administrators and user impersonation';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE app_user ADD administrator BOOLEAN DEFAULT false NOT NULL');
    $this->addSql('ALTER TABLE audit_log ADD impersonator_id INT DEFAULT NULL REFERENCES app_user (id) ON DELETE SET NULL');
    $this->addSql('ALTER TABLE audit_log ADD impersonator_email VARCHAR(180) DEFAULT NULL');
    $this->addSql('CREATE INDEX audit_log_impersonator_created ON audit_log (impersonator_id, created_at)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP INDEX audit_log_impersonator_created');
    $this->addSql('ALTER TABLE audit_log DROP impersonator_email');
    $this->addSql('ALTER TABLE audit_log DROP impersonator_id');
    $this->addSql('ALTER TABLE app_user DROP administrator');
  }
}
