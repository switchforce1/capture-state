<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Persistent notifications of the platform, kept until their user deletes them.
 * Every query is scoped to one user: nobody reads or changes another's.
 */
final class NotificationRepository
{
  public const string TYPE_SCHEDULE_RUN = 'schedule_run';
  /** Notifications kept per user: the oldest read ones go beyond. */
  public const int MAX_PER_USER = 500;

  public function __construct(private readonly Connection $db)
  {
  }

  /** @return int the id of the new notification */
  public function add(int $userId, string $type, string $subject, ?string $status, ?string $body, ?int $scheduleId = null, ?int $runId = null): int
  {
    $id = (int) $this->db->fetchOne(
      'INSERT INTO notification (user_id, type, schedule_id, run_id, subject, status, body, created_at)
       VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP) RETURNING id',
      [$userId, $type, $scheduleId, $runId, mb_substr($subject, 0, 255), $status, $body],
    );
    // Bounded: the oldest read notifications beyond the limit are removed.
    $this->db->executeStatement(
      'DELETE FROM notification WHERE user_id = ? AND read_at IS NOT NULL AND id NOT IN (
         SELECT id FROM notification WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT '.self::MAX_PER_USER.'
       )',
      [$userId, $userId],
    );

    return $id;
  }

  public function countUnread(int $userId): int
  {
    return (int) $this->db->fetchOne('SELECT COUNT(*) FROM notification WHERE user_id = ? AND read_at IS NULL', [$userId]);
  }

  public function count(int $userId, bool $unreadOnly = false): int
  {
    return (int) $this->db->fetchOne(
      'SELECT COUNT(*) FROM notification WHERE user_id = ?'.($unreadOnly ? ' AND read_at IS NULL' : ''),
      [$userId],
    );
  }

  /**
   * Newest first, with what the run produced when it still exists.
   *
   * @return list<array{id: int, type: string, schedule_id: int|null, run_id: int|null, subject: string, status: string|null,
   *   body: string|null, created_at: string, read_at: string|null, snapshot_id: int|null, comparison_id: int|null,
   *   group_snapshot_id: int|null, group_comparison_id: int|null, ai_analyses: int|null}>
   */
  public function list(int $userId, int $limit, int $offset = 0, bool $unreadOnly = false): array
  {
    $rows = $this->db->fetchAllAssociative(
      'SELECT n.id, n.type, n.schedule_id, n.run_id, n.subject, n.status, n.body, n.created_at, n.read_at,
              r.snapshot_id, r.comparison_id, r.group_snapshot_id, r.group_comparison_id, r.ai_analyses
       FROM notification n LEFT JOIN capture_schedule_run r ON r.id = n.run_id
       WHERE n.user_id = ?'.($unreadOnly ? ' AND n.read_at IS NULL' : '').'
       ORDER BY n.created_at DESC, n.id DESC LIMIT '.max(1, $limit).' OFFSET '.max(0, $offset),
      [$userId],
    );

    return array_map(static function (array $row): array {
      foreach (['id', 'schedule_id', 'run_id', 'snapshot_id', 'comparison_id', 'group_snapshot_id', 'group_comparison_id', 'ai_analyses'] as $key) {
        $row[$key] = $row[$key] === null ? null : (int) $row[$key];
      }

      return $row;
    }, $rows);
  }

  /** @return array{schedule_id: int|null, run_id: int|null}|null */
  public function find(int $userId, int $id): ?array
  {
    $row = $this->db->fetchAssociative('SELECT schedule_id, run_id FROM notification WHERE id = ? AND user_id = ?', [$id, $userId]);

    return $row === false ? null : [
      'schedule_id' => $row['schedule_id'] === null ? null : (int) $row['schedule_id'],
      'run_id' => $row['run_id'] === null ? null : (int) $row['run_id'],
    ];
  }

  /** @return bool whether the notification is the user's */
  public function markRead(int $userId, int $id, bool $read = true): bool
  {
    return $this->db->executeStatement(
      'UPDATE notification SET read_at = '.($read ? 'COALESCE(read_at, CURRENT_TIMESTAMP)' : 'NULL').' WHERE id = ? AND user_id = ?',
      [$id, $userId],
    ) > 0;
  }

  /** @return int how many were marked */
  public function markAllRead(int $userId): int
  {
    return $this->db->executeStatement('UPDATE notification SET read_at = CURRENT_TIMESTAMP WHERE user_id = ? AND read_at IS NULL', [$userId]);
  }

  /** @return bool whether the notification was the user's */
  public function delete(int $userId, int $id): bool
  {
    return $this->db->executeStatement('DELETE FROM notification WHERE id = ? AND user_id = ?', [$id, $userId]) > 0;
  }

  /** @return int how many read notifications were deleted */
  public function deleteRead(int $userId): int
  {
    return $this->db->executeStatement('DELETE FROM notification WHERE user_id = ? AND read_at IS NOT NULL', [$userId]);
  }
}
