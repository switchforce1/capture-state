<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Response schema of the sources (from an OpenAPI import or typed in), used by
 * the verification "conforms to the JSON schema", and breaking changes of comparisons.
 */
final class Version20270103100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Response schema of sources, breaking changes of comparisons';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE source ADD response_schema TEXT DEFAULT NULL');
    $this->addSql('ALTER TABLE comparison ADD breaking_changes INT DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE comparison DROP breaking_changes');
    $this->addSql('ALTER TABLE source DROP response_schema');
  }
}
