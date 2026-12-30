<?php

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\EncryptedTextType;
use Doctrine\ORM\Mapping as ORM;
use Scheb\TwoFactorBundle\Model\BackupCodeInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
class User implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorInterface, BackupCodeInterface
{
  use HasUuid;

  public const int BACKUP_CODES = 10;

  /** Administers the application, unlike the admin role of an organization (OrganizationRoles). */
  public const string ROLE_ADMINISTRATOR = 'ROLE_ADMIN';

  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\Column(length: 180, unique: true)]
  private string $email;

  /** Empty for an account created with Google: no password matches it until its owner sets one. */
  #[ORM\Column]
  private string $password = '';

  /** The linked Google account (its stable identifier, not its address), see App\Security\Google\GoogleAccounts. */
  #[ORM\Column(length: 255, unique: true, nullable: true)]
  private ?string $googleId = null;

  /** The TOTP secret, sealed like the sources' secrets; null while two-factor authentication is off. */
  #[ORM\Column(type: EncryptedTextType::NAME, nullable: true)]
  private ?string $totpSecret = null;

  /** @var list<string>|null SHA-256 hashes of the unused backup codes, each usable once */
  #[ORM\Column(type: 'json', nullable: true)]
  private ?array $totpBackupCodes = null;

  /** Given by the command app:user:administrator only. */
  #[ORM\Column(options: ['default' => false])]
  private bool $administrator = false;

  /** Off, the account cannot be used at all, see App\Security\AccountChecker. */
  #[ORM\Column(options: ['default' => true])]
  private bool $enabled = true;

  public function __construct(string $email)
  {
    $this->initializeUuid();
    $this->email = self::normalizeEmail($email);
  }

  public static function normalizeEmail(string $email): string
  {
    return strtolower(trim($email));
  }

  public function getId(): ?int
  {
    return $this->id;
  }

  public function getEmail(): string
  {
    return $this->email;
  }

  public function getUserIdentifier(): string
  {
    return $this->email;
  }

  public function getRoles(): array
  {
    if (!$this->enabled) {
      // Unlike those of an open session, which ends there.
      return [];
    }

    return $this->administrator ? ['ROLE_USER', self::ROLE_ADMINISTRATOR] : ['ROLE_USER'];
  }

  public function isEnabled(): bool
  {
    return $this->enabled;
  }

  public function setEnabled(bool $enabled): void
  {
    $this->enabled = $enabled;
  }

  public function isAdministrator(): bool
  {
    return $this->administrator;
  }

  public function setAdministrator(bool $administrator): void
  {
    $this->administrator = $administrator;
  }

  public function getPassword(): string
  {
    return $this->password;
  }

  public function setPassword(string $password): void
  {
    $this->password = $password;
  }

  public function getGoogleId(): ?string
  {
    return $this->googleId;
  }

  public function setGoogleId(string $googleId): void
  {
    $this->googleId = $googleId;
  }

  public function isTotpAuthenticationEnabled(): bool
  {
    return $this->totpSecret !== null;
  }

  public function getTotpAuthenticationUsername(): string
  {
    return $this->email;
  }

  public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
  {
    return $this->totpSecret === null ? null : self::totpConfiguration($this->totpSecret);
  }

  public static function totpConfiguration(string $secret): TotpConfiguration
  {
    return new TotpConfiguration($secret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
  }

  /**
   * Turns two-factor authentication on with a confirmed secret and new backup codes.
   *
   * @param list<string> $backupCodes in clear, shown once by the caller; only their hashes are kept
   */
  public function enableTotp(string $secret, array $backupCodes): void
  {
    $this->totpSecret = $secret;
    $this->setBackupCodes($backupCodes);
  }

  public function disableTotp(): void
  {
    $this->totpSecret = null;
    $this->totpBackupCodes = null;
  }

  /** @param list<string> $codes in clear */
  public function setBackupCodes(array $codes): void
  {
    $this->totpBackupCodes = array_map(self::hashBackupCode(...), $codes);
  }

  public function countBackupCodes(): int
  {
    return count($this->totpBackupCodes ?? []);
  }

  public function isBackupCode(string $code): bool
  {
    return in_array(self::hashBackupCode($code), $this->totpBackupCodes ?? [], true);
  }

  public function invalidateBackupCode(string $code): void
  {
    $this->totpBackupCodes = array_values(array_diff($this->totpBackupCodes ?? [], [self::hashBackupCode($code)]));
  }

  private static function hashBackupCode(string $code): string
  {
    return hash('sha256', strtoupper(preg_replace('/[\s-]+/', '', $code) ?? ''));
  }
}
