<?php

declare(strict_types=1);

namespace App\Builder;

use App\Audit\AuditLog;
use App\Entity\SourceGroup;
use Doctrine\DBAL\Connection;

/**
 * Deletes a collection with all it holds: sources, journeys, scenarios, schedules, captures and comparisons.
 * For application administrators, who delete any collection without changing any (App\Organization\CollectionAccess).
 *
 * In SQL, outside the capture_access filter and ReadOnlyGuard, in one transaction: the caller checks who may. The
 * rest follows by ON DELETE: add here any new reference to a source, a capture or a collection capture without it.
 */
final class CollectionRemover
{
  private const string SOURCES = 'SELECT id FROM source WHERE source_group_id = :group';
  private const string CAPTURES = 'SELECT id FROM snapshot WHERE source_id IN ('.self::SOURCES.')';
  private const string GROUP_CAPTURES = 'SELECT id FROM source_group_snapshot WHERE source_group_id = :group';

  public function __construct(
    private readonly Connection $connection,
    private readonly AuditLog $audit,
  ) {
  }

  public function remove(SourceGroup $group): void
  {
    $id = (int) $group->getId();
    $this->connection->transactional(static function (Connection $connection) use ($id): void {
      foreach ([
        // A capture or an edit under way waits, then finds nothing.
        'SELECT id FROM source_group WHERE id = :group FOR UPDATE',
        // Another collection's comparison with one of its captures cannot stay either.
        'DELETE FROM comparison WHERE source_id IN ('.self::SOURCES.') OR snapshot1_id IN ('.self::CAPTURES.') OR snapshot2_id IN ('.self::CAPTURES.')',
        'DELETE FROM source_group_comparison WHERE source_group_snapshot1_id IN ('.self::GROUP_CAPTURES.') OR source_group_snapshot2_id IN ('.self::GROUP_CAPTURES.')',
        // A source moved to another collection since keeps its captures.
        'UPDATE snapshot SET source_group_snapshot_id = NULL WHERE source_group_snapshot_id IN ('.self::GROUP_CAPTURES.') AND source_id NOT IN ('.self::SOURCES.')',
        'DELETE FROM snapshot WHERE source_id IN ('.self::SOURCES.')',
        'DELETE FROM source_group_snapshot WHERE source_group_id = :group',
        'DELETE FROM source WHERE source_group_id = :group',
        'DELETE FROM source_group WHERE id = :group',
      ] as $sql) {
        $connection->executeStatement($sql, ['group' => $id]);
      }
    });
    $this->audit->record(AuditLog::COLLECTION_DELETED, 'collection', $id, $group->getName(), $group->getOrganization());
  }
}
