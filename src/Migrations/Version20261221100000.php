<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Jetons d’accès personnels à l’API et au serveur MCP';
  }

  public function up(Schema $schema): void
  {
    // Only a SHA-256 hash of the token is stored: the token itself is shown once, when created.
    $this->addSql(<<<'SQL'
      CREATE TABLE api_token (
        id SERIAL PRIMARY KEY,
        user_id INT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
        name VARCHAR(100) NOT NULL,
        token_hash CHAR(64) NOT NULL,
        token_hint VARCHAR(16) NOT NULL,
        created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
        expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
        last_used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
      )
      SQL);
    $this->addSql('CREATE UNIQUE INDEX api_token_hash ON api_token(token_hash)');
    $this->addSql('CREATE INDEX api_token_user ON api_token(user_id)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE api_token');
  }
}
