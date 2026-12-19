<?php

declare(strict_types=1);

namespace App\Doctrine;

use App\Ai\ConnectorVault;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\TextType;

/**
 * A TEXT column sealed with ConnectorVault (AI_CONNECTOR_KEY): the secrets of a source (headers,
 * cookies, query, body, options) never reach the database, its logs or its backups in clear.
 *
 * Entities keep the clear value, so Doctrine compares clear values and a loaded source is never
 * written again for nothing. A sealed value starts with PREFIX; a value without it is read as is,
 * as written before Version20261227100000 encrypted the existing rows.
 */
final class EncryptedTextType extends TextType
{
  public const NAME = 'encrypted_text';
  public const PREFIX = 'cs-sealed:v1:';

  /** @var (\Closure(): ConnectorVault)|null */
  private static ?\Closure $vault = null;

  /**
   * Called when the kernel boots (App\Kernel::boot()), since Doctrine creates types itself.
   *
   * @param \Closure(): ConnectorVault $vault
   */
  public static function useVault(\Closure $vault): void
  {
    self::$vault = $vault;
  }

  public static function isSealed(string $value): bool
  {
    return str_starts_with($value, self::PREFIX);
  }

  public static function seal(ConnectorVault $vault, #[\SensitiveParameter] string $value): string
  {
    return self::PREFIX.$vault->seal($value);
  }

  public static function open(ConnectorVault $vault, string $value): string
  {
    return self::isSealed($value) ? $vault->open(substr($value, strlen(self::PREFIX))) : $value;
  }

  public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): mixed
  {
    // Nothing to hide in an empty value.
    if ($value === null || $value === '') {
      return $value;
    }

    return self::seal(self::vault(), (string) $value);
  }

  public function convertToPHPValue(mixed $value, AbstractPlatform $platform): mixed
  {
    $value = parent::convertToPHPValue($value, $platform);
    if (!is_string($value) || !self::isSealed($value)) {
      return $value;
    }

    return self::open(self::vault(), $value);
  }

  private static function vault(): ConnectorVault
  {
    return (self::$vault ?? throw new \LogicException('EncryptedTextType needs a vault: App\Kernel::boot() sets it.'))();
  }
}
