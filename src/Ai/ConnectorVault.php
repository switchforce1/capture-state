<?php

namespace App\Ai;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class ConnectorVault
{
  public function __construct(#[Autowire('%env(AI_CONNECTOR_KEY)%')] private readonly string $encodedKey)
  {
  }

  private function key(): string
  {
    $key = base64_decode($this->encodedKey, true);
    if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
      throw new \RuntimeException('Le chiffrement des secrets (AI_CONNECTOR_KEY) doit être configuré sur le serveur.');
    }
    return $key;
  }

  public function seal(#[\SensitiveParameter] string $secret): string
  {
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce.sodium_crypto_secretbox($secret, $nonce, $this->key()));
  }

  public function open(string $sealed): string
  {
    $bytes = base64_decode($sealed, true);
    if ($bytes === false || strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
      throw new \RuntimeException('Secret chiffré illisible.');
    }
    $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    $key = sodium_crypto_secretbox_open(substr($bytes, $size), substr($bytes, 0, $size), $this->key());
    if ($key === false) {
      throw new \RuntimeException('Secret chiffré illisible.');
    }
    return $key;
  }
}
