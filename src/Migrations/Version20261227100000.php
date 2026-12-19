<?php

namespace App\Migrations;

use App\Ai\ConnectorVault;
use App\Doctrine\EncryptedTextType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Seals the secrets of the existing sources with AI_CONNECTOR_KEY, as EncryptedTextType writes the new
 * ones; down() opens them again. Both skip the values already in the expected state, so a run can be
 * repeated. Keep the key: without it, the sealed values cannot be read again.
 */
final class Version20261227100000 extends AbstractMigration
{
  private const COLUMNS = ['headers', 'cookies', 'query', 'body', 'options'];

  public function getDescription(): string
  {
    return 'Sources : chiffrement des en-têtes, cookies, paramètres, corps et options';
  }

  public function up(Schema $schema): void
  {
    $this->rewrite(static fn (ConnectorVault $vault, string $value): ?string => $value === '' || EncryptedTextType::isSealed($value)
      ? null
      : EncryptedTextType::seal($vault, $value));
  }

  public function down(Schema $schema): void
  {
    $this->rewrite(static fn (ConnectorVault $vault, string $value): ?string => EncryptedTextType::isSealed($value)
      ? EncryptedTextType::open($vault, $value)
      : null);
  }

  /**
   * @param \Closure(ConnectorVault, string): ?string $convert the new value, null to keep the row's
   */
  private function rewrite(\Closure $convert): void
  {
    $rows = $this->connection->fetchAllAssociative(sprintf(
      'SELECT id, %1$s FROM source WHERE %2$s ORDER BY id',
      implode(', ', self::COLUMNS),
      implode(' OR ', array_map(static fn (string $column): string => "$column IS NOT NULL", self::COLUMNS)),
    ));
    if ($rows === []) {
      return;
    }

    $key = (string) ($_SERVER['AI_CONNECTOR_KEY'] ?? $_ENV['AI_CONNECTOR_KEY'] ?? getenv('AI_CONNECTOR_KEY') ?: '');
    $decoded = base64_decode($key, true);
    $this->abortIf(
      $decoded === false || strlen($decoded) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
      'AI_CONNECTOR_KEY doit être défini (32 octets en base64) pour chiffrer ou déchiffrer les secrets des sources.',
    );
    $vault = new ConnectorVault($key);

    foreach ($rows as $row) {
      $changes = [];
      foreach (self::COLUMNS as $column) {
        if ($row[$column] !== null && null !== $value = $convert($vault, $row[$column])) {
          $changes[$column] = $value;
        }
      }
      if ($changes === []) {
        continue;
      }
      $this->addSql(
        sprintf('UPDATE source SET %s WHERE id = :id', implode(', ', array_map(static fn (string $column): string => "$column = :$column", array_keys($changes)))),
        $changes + ['id' => $row['id']],
        ['id' => ParameterType::INTEGER],
      );
    }
  }
}
