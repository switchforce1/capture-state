<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
  #[ORM\Id]
  #[ORM\GeneratedValue]
  #[ORM\Column]
  private ?int $id = null;

  #[ORM\Column(length: 180, unique: true)]
  private string $email;

  #[ORM\Column]
  private string $password = '';

  #[ORM\Column(type: 'json', options: ['default' => '{}'])]
  private array $aiConnectors = [];

  public function connectors(): array
  {
    return $this->aiConnectors;
  }

  public function configureConnector(string $provider, string $model, string $sealedKey, bool $enabled, bool $preferred): void
  {
    $this->aiConnectors[$provider] = [
      'model' => $model, 'key' => $sealedKey, 'enabled' => $enabled,
      'default' => $enabled && ($preferred || ($this->aiConnectors[$provider]['default'] ?? false)),
    ];
    if ($enabled && $preferred) {
      foreach (array_keys($this->aiConnectors) as $name) {
        $this->aiConnectors[$name]['default'] = $name === $provider;
      }
    }
    if (!array_filter($this->aiConnectors, static fn ($item) => $item['default'])) {
      foreach ($this->aiConnectors as $name => $item) {
        if ($item['enabled']) {
          $this->aiConnectors[$name]['default'] = true;
          break;
        }
      }
    }
  }

  public function __construct(string $email)
  {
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

  public function getUserIdentifier(): string
  {
    return $this->email;
  }

  public function getRoles(): array
  {
    return ['ROLE_USER'];
  }

  public function getPassword(): string
  {
    return $this->password;
  }

  public function setPassword(string $password): void
  {
    $this->password = $password;
  }
}
