<?php

declare(strict_types=1);

namespace Tests\Unit\Doctrine;

use App\Ai\ConnectorVault;
use App\Doctrine\EncryptedTextType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Tests\Support\UnitTester;

final class EncryptedTextTypeCest
{
  private EncryptedTextType $type;
  private PostgreSQLPlatform $platform;
  private ConnectorVault $vault;

  public function _before(): void
  {
    $this->vault = new ConnectorVault(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $vault = $this->vault;
    EncryptedTextType::useVault(static fn (): ConnectorVault => $vault);
    $this->type = new EncryptedTextType();
    $this->platform = new PostgreSQLPlatform();
  }

  public function sealsWhatItWritesAndOpensWhatItReads(UnitTester $I): void
  {
    $secret = '{"Authorization":"Bearer secret-token"}';

    $stored = $this->type->convertToDatabaseValue($secret, $this->platform);

    $I->assertStringStartsWith(EncryptedTextType::PREFIX, $stored);
    $I->assertStringNotContainsString('secret-token', $stored);
    // A new nonce each time: equal secrets do not look equal in the database.
    $I->assertNotSame($stored, $this->type->convertToDatabaseValue($secret, $this->platform));
    $I->assertSame($secret, $this->type->convertToPHPValue($stored, $this->platform));
  }

  public function leavesEmptyAndLegacyValuesAsTheyAre(UnitTester $I): void
  {
    $I->assertNull($this->type->convertToDatabaseValue(null, $this->platform));
    $I->assertSame('', $this->type->convertToDatabaseValue('', $this->platform));
    $I->assertNull($this->type->convertToPHPValue(null, $this->platform));
    // Written before the migration sealed the existing rows.
    $I->assertSame('{"page":1}', $this->type->convertToPHPValue('{"page":1}', $this->platform));
  }

  public function refusesAnotherKeyOrAnAlteredValue(UnitTester $I): void
  {
    $stored = $this->type->convertToDatabaseValue('payload', $this->platform);

    $other = new ConnectorVault(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    $I->expectThrowable(\RuntimeException::class, static fn () => EncryptedTextType::open($other, $stored));
    $altered = substr($stored, 0, -4).(str_ends_with($stored, 'AAAA') ? 'BBBB' : 'AAAA');
    $I->expectThrowable(\RuntimeException::class, fn () => $this->type->convertToPHPValue($altered, $this->platform));
  }

  public function needsAConfiguredKey(UnitTester $I): void
  {
    EncryptedTextType::useVault(static fn (): ConnectorVault => new ConnectorVault(''));

    $I->expectThrowable(
      new \RuntimeException('Le chiffrement des secrets (AI_CONNECTOR_KEY) doit être configuré sur le serveur.'),
      fn () => $this->type->convertToDatabaseValue('secret', $this->platform),
    );
    // Nothing to seal, nothing needed.
    $I->assertNull($this->type->convertToDatabaseValue(null, $this->platform));
  }
}
