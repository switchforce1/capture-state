<?php

declare(strict_types=1);

namespace App\Retention;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Deletes the captures older than the retention of their collection (SourceGroup::$retentionDays),
 * every night (App\Scheduler\CaptureScheduleProvider) or with app:captures:purge.
 *
 * A capture is always kept while something still uses it:
 * - the last capture of its source in each environment, which the next one is compared with and shares its content with;
 * - a capture compared (comparison), a reference or the last capture of a schedule;
 * - a capture with a conversation with the AI, or linked from a scenario run;
 * - a capture of a collection capture that is compared, or a reference or the last of a schedule;
 * - a capture holding the content of a kept capture (Snapshot::$payloadSnapshot).
 * A collection capture left empty by the purge goes with it, unless it is still used.
 *
 * In SQL, outside the capture_access filter: the purge runs for every account.
 */
final class CaptureRetention
{
  /** Captures deleted per transaction, so that a large purge never holds the table for long. */
  public const BATCH = 500;

  /** A collection capture still compared, or a reference or the last of a schedule. */
  private const GROUP_SNAPSHOT_USED = <<<'SQL'
    EXISTS (SELECT 1 FROM source_group_comparison gc WHERE gc.source_group_snapshot1_id = %1$s OR gc.source_group_snapshot2_id = %1$s)
    OR EXISTS (SELECT 1 FROM capture_schedule cs WHERE cs.reference_group_snapshot_id = %1$s OR cs.last_group_snapshot_id = %1$s)
    SQL;

  public function __construct(private readonly Connection $connection)
  {
  }

  /**
   * @param bool $dryRun counts what would be deleted, without deleting it
   */
  public function purge(\DateTimeImmutable $now, bool $dryRun = false): PurgeResult
  {
    if ($dryRun) {
      return new PurgeResult((int) $this->connection->fetchOne(
        'SELECT COUNT(*) FROM ('.$this->purgeableSql().') purgeable',
        ['now' => $now],
        ['now' => Types::DATETIME_IMMUTABLE],
      ), 0, true);
    }

    $captures = 0;
    $groupSnapshots = 0;
    do {
      [$deleted, $emptied] = $this->connection->transactional(function (Connection $connection) use ($now): array {
        // Captures that share a content first: the capture holding it comes once they are gone.
        $rows = $connection->fetchAllAssociative(
          $this->purgeableSql().' ORDER BY (purgeable.payload_snapshot_id IS NULL), purgeable.id LIMIT '.self::BATCH,
          ['now' => $now],
          ['now' => Types::DATETIME_IMMUTABLE],
        );
        if ($rows === []) {
          return [0, 0];
        }
        $ids = array_map('intval', array_column($rows, 'id'));
        $groups = array_values(array_unique(array_map('intval', array_filter(array_column($rows, 'source_group_snapshot_id')))));
        $deleted = $connection->executeStatement('DELETE FROM snapshot WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        $emptied = $groups === [] ? 0 : $connection->executeStatement(
          'DELETE FROM source_group_snapshot gs WHERE gs.id IN (?) AND NOT EXISTS (SELECT 1 FROM snapshot s WHERE s.source_group_snapshot_id = gs.id) AND NOT ('.sprintf(self::GROUP_SNAPSHOT_USED, 'gs.id').')',
          [$groups],
          [ArrayParameterType::INTEGER],
        );

        return [$deleted, $emptied];
      });
      $captures += $deleted;
      $groupSnapshots += $emptied;
    } while ($deleted === self::BATCH);

    return new PurgeResult($captures, $groupSnapshots, false);
  }

  /** The captures to delete: past the retention of their collection, used by nothing. */
  private function purgeableSql(): string
  {
    $groupUsed = sprintf(self::GROUP_SNAPSHOT_USED, 's.source_group_snapshot_id');

    return <<<SQL
      WITH expired AS (
        SELECT s.id, s.source_group_snapshot_id, s.payload_snapshot_id
        FROM snapshot s
        JOIN source src ON src.id = s.source_id
        JOIN source_group g ON g.id = src.source_group_id
        WHERE g.retention_days IS NOT NULL
          AND s.created_at < CAST(:now AS TIMESTAMP(0)) - g.retention_days * INTERVAL '1 day'
          AND s.id <> (SELECT MAX(l.id) FROM snapshot l WHERE l.source_id = s.source_id AND l.environment_name IS NOT DISTINCT FROM s.environment_name)
          AND NOT EXISTS (SELECT 1 FROM comparison c WHERE c.snapshot1_id = s.id OR c.snapshot2_id = s.id)
          AND NOT EXISTS (SELECT 1 FROM capture_schedule cs WHERE cs.reference_snapshot_id = s.id OR cs.last_snapshot_id = s.id)
          AND NOT EXISTS (SELECT 1 FROM ai_snapshot_question q WHERE q.snapshot_id = s.id)
          AND NOT EXISTS (SELECT 1 FROM scenario_run r, json_array_elements(r.steps) step WHERE step->>'snapshot_id' = s.id::text)
          AND (s.source_group_snapshot_id IS NULL OR NOT ($groupUsed))
      )
      SELECT purgeable.* FROM expired purgeable
      WHERE NOT EXISTS (
        SELECT 1 FROM snapshot sharing
        WHERE sharing.payload_snapshot_id = purgeable.id AND sharing.id NOT IN (SELECT id FROM expired)
      )
      SQL;
  }
}
