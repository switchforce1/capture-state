<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The notification channels of a user: where the reports of their schedules go besides the bell.
 * Every query is scoped to one user, but digestChannels(), which the worker runs for everyone. The
 * address (an e-mail address or a webhook URL, which often holds a token) and the signing secret
 * are stored sealed (ConnectorVault): only target_hint, a masked form, is shown.
 */
final class NotificationChannelRepository
{
  public const string TYPE_EMAIL = 'email';
  public const string TYPE_SLACK = 'slack';
  public const string TYPE_TEAMS = 'teams';
  public const string TYPE_DISCORD = 'discord';
  public const string TYPE_WEBHOOK = 'webhook';
  public const array TYPES = [self::TYPE_EMAIL, self::TYPE_SLACK, self::TYPE_TEAMS, self::TYPE_DISCORD, self::TYPE_WEBHOOK];

  public const string DIGEST_NONE = 'none';
  public const string DIGEST_DAILY = 'daily';
  public const string DIGEST_WEEKLY = 'weekly';
  public const array DIGESTS = [self::DIGEST_NONE, self::DIGEST_DAILY, self::DIGEST_WEEKLY];

  public const int MAX_PER_USER = 20;

  private const string COLUMNS = 'id, uuid, name, type, target_hint, enabled::int AS enabled, digest, digest_ai_connector_id, locale,
    created_at, last_sent_at, last_error, last_digest_at, (sealed_secret IS NOT NULL)::int AS has_secret';

  public function __construct(private readonly Connection $db)
  {
  }

  /**
   * @return array<int, array<string, mixed>> id => channel, without its sealed values
   */
  public function listFor(int $userId): array
  {
    return $this->db->fetchAllAssociativeIndexed(
      // The first column becomes the index: id stays in each row too.
      'SELECT id AS key, '.self::COLUMNS.' FROM notification_channel WHERE user_id = ? ORDER BY name, id',
      [$userId],
    );
  }

  public function count(int $userId): int
  {
    return (int) $this->db->fetchOne('SELECT COUNT(*) FROM notification_channel WHERE user_id = ?', [$userId]);
  }

  /**
   * A channel with its sealed address and secret, for sending.
   *
   * @return array<string, mixed>|null
   */
  public function findSealed(int $userId, int $id): ?array
  {
    $channel = $this->db->fetchAssociative(
      'SELECT '.self::COLUMNS.', user_id, sealed_target, sealed_secret FROM notification_channel WHERE user_id = ? AND id = ?',
      [$userId, $id],
    );

    return $channel === false ? null : $channel;
  }

  /**
   * The enabled channels among $ids that belong to the user, the others ignored.
   *
   * @param list<int> $ids
   *
   * @return list<int>
   */
  public function enabledIds(int $userId, array $ids): array
  {
    if ($ids === []) {
      return [];
    }

    return array_map('intval', $this->db->fetchFirstColumn(
      'SELECT id FROM notification_channel WHERE user_id = ? AND enabled AND id IN (?) ORDER BY id',
      [$userId, $ids],
      [ParameterType::INTEGER, ArrayParameterType::INTEGER],
    ));
  }

  /** @return int the id of the new channel */
  public function create(int $userId, string $name, string $type, string $sealedTarget, string $targetHint, ?string $sealedSecret, string $digest, ?int $digestConnectorId, string $locale): int
  {
    return (int) $this->db->fetchOne(
      'INSERT INTO notification_channel (user_id, name, type, sealed_target, target_hint, sealed_secret, digest, digest_ai_connector_id, locale, created_at)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP) RETURNING id',
      [$userId, $name, $type, $sealedTarget, $targetHint, $sealedSecret, $digest, $digestConnectorId, $locale],
    );
  }

  /**
   * @param array{sealed_target: string, target_hint: string}|null $target null keeps the current address
   */
  public function update(int $userId, int $id, string $name, ?array $target, string $digest, ?int $digestConnectorId, bool $enabled, string $locale): bool
  {
    $values = ['name' => $name, 'digest' => $digest, 'digest_ai_connector_id' => $digestConnectorId, 'enabled' => $enabled, 'locale' => $locale];
    if ($target !== null) {
      $values += $target;
    }

    return $this->db->update('notification_channel', $values, ['user_id' => $userId, 'id' => $id], ['enabled' => ParameterType::BOOLEAN]) > 0;
  }

  public function replaceSecret(int $userId, int $id, string $sealedSecret): bool
  {
    return $this->db->update('notification_channel', ['sealed_secret' => $sealedSecret], ['user_id' => $userId, 'id' => $id, 'type' => self::TYPE_WEBHOOK]) > 0;
  }

  public function delete(int $userId, int $id): bool
  {
    return $this->db->delete('notification_channel', ['user_id' => $userId, 'id' => $id]) > 0;
  }

  /** The outcome of the last sending: a channel that fails says so on its page. */
  public function recordDelivery(int $id, \DateTimeImmutable $at, ?string $error): void
  {
    $this->db->executeStatement(
      'UPDATE notification_channel SET last_sent_at = CASE WHEN ? THEN ? ELSE last_sent_at END, last_error = ? WHERE id = ?',
      [$error === null, $at->format('Y-m-d H:i:s'), $error === null ? null : mb_substr($error, 0, 1000), $id],
      [ParameterType::BOOLEAN],
    );
  }

  /**
   * The enabled e-mail channels of every user with this digest, for the worker.
   *
   * @return list<array<string, mixed>>
   */
  public function digestChannels(string $digest): array
  {
    return $this->db->fetchAllAssociative(
      'SELECT '.self::COLUMNS.', user_id, sealed_target FROM notification_channel WHERE digest = ? AND enabled AND type = ? ORDER BY id',
      [$digest, self::TYPE_EMAIL],
    );
  }

  /**
   * The runs of the user's schedules that finished in (since, until], oldest first, for a digest.
   *
   * @return list<array{uuid: string, schedule_uuid: string, name: string, status: string, message: ?string, finished_at: string}>
   */
  public function runsBetween(int $userId, \DateTimeImmutable $since, \DateTimeImmutable $until): array
  {
    return $this->db->fetchAllAssociative(
      'SELECT r.uuid, s.uuid AS schedule_uuid, s.name, r.status, r.message, r.finished_at
       FROM capture_schedule_run r JOIN capture_schedule s ON s.id = r.schedule_id
       WHERE s.owner_id = ? AND r.finished_at > ? AND r.finished_at <= ?
       ORDER BY r.finished_at, r.id',
      [$userId, $since->format('Y-m-d H:i:s'), $until->format('Y-m-d H:i:s')],
    );
  }

  public function markDigest(int $id, \DateTimeImmutable $at): void
  {
    $this->db->executeStatement('UPDATE notification_channel SET last_digest_at = ? WHERE id = ?', [$at->format('Y-m-d H:i:s'), $id]);
  }
}
