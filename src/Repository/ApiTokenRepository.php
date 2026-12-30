<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Personal access tokens to the API and the MCP server. Only their SHA-256 hash
 * is stored; every query but the authentication lookup is scoped to one user.
 */
final class ApiTokenRepository
{
  public const string PREFIX = 'cs_';
  /** Tokens a user may hold at once. */
  public const int MAX_PER_USER = 20;
  /** Lifetimes offered, in days. */
  public const array LIFETIMES = [30, 90, 365];
  /** last_used_at is written at most this often, not on every request. */
  private const int USAGE_PRECISION = 300;

  public function __construct(private readonly Connection $db)
  {
  }

  /**
   * Creates a token and returns it in clear: this is the only time it is known.
   *
   * @return array{id: int, token: string}
   */
  public function create(int $userId, string $name, int $days): array
  {
    if (!in_array($days, self::LIFETIMES, true)) {
      throw new \InvalidArgumentException('Unsupported token lifetime.');
    }
    $token = self::PREFIX.bin2hex(random_bytes(24));
    $id = (int) $this->db->fetchOne(
      "INSERT INTO api_token (user_id, name, token_hash, token_hint, created_at, expires_at)
       VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP + CAST(? AS INTERVAL)) RETURNING id",
      [$userId, mb_substr(trim($name), 0, 100), self::hash($token), substr($token, 0, 9), "$days days"],
    );

    return ['id' => $id, 'token' => $token];
  }

  /** The user id of a valid, unexpired token, and notes its use. */
  public function authenticate(string $token): ?int
  {
    if (!str_starts_with($token, self::PREFIX) || strlen($token) > 128) {
      return null;
    }
    $row = $this->db->fetchAssociative(
      'SELECT id, user_id, last_used_at FROM api_token WHERE token_hash = ? AND expires_at > CURRENT_TIMESTAMP',
      [self::hash($token)],
    );
    if ($row === false) {
      return null;
    }
    if ($row['last_used_at'] === null || strtotime((string) $row['last_used_at']) < time() - self::USAGE_PRECISION) {
      $this->db->executeStatement('UPDATE api_token SET last_used_at = CURRENT_TIMESTAMP WHERE id = ?', [$row['id']]);
    }

    return (int) $row['user_id'];
  }

  public function count(int $userId): int
  {
    return (int) $this->db->fetchOne('SELECT COUNT(*) FROM api_token WHERE user_id = ?', [$userId]);
  }

  /**
   * Newest first.
   *
   * @return list<array{id: int, uuid: string, name: string, token_hint: string, created_at: string, expires_at: string, last_used_at: string|null, expired: bool}>
   */
  public function list(int $userId): array
  {
    return array_map(static function (array $row): array {
      $row['id'] = (int) $row['id'];
      $row['expired'] = (bool) $row['expired'];

      return $row;
    }, $this->db->fetchAllAssociative(
      'SELECT id, uuid, name, token_hint, created_at, expires_at, last_used_at, expires_at <= CURRENT_TIMESTAMP AS expired
       FROM api_token WHERE user_id = ? ORDER BY created_at DESC, id DESC',
      [$userId],
    ));
  }

  public function revoke(int $userId, int $id): bool
  {
    return $this->db->delete('api_token', ['id' => $id, 'user_id' => $userId]) > 0;
  }

  private static function hash(string $token): string
  {
    return hash('sha256', $token);
  }
}
