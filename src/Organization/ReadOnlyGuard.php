<?php

declare(strict_types=1);

namespace App\Organization;

use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Comparison;
use App\Entity\Environment;
use App\Entity\ScenarioRun;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroupSnapshot;
use App\Entity\WebJourneyRun;
use App\Permission\Restrictable;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * Refuses, on flush, any change a viewer would make to what their collection holds (and to an
 * environment shared with them as a viewer): the last check, behind the admin's buttons and the
 * early checks of actions, whatever path the change took. An application administrator creates, runs and
 * deletes everywhere, and changes only what is theirs or shared with them.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class ReadOnlyGuard
{
  /** What App\Permission\PermissionEditor changes, by who may, even without the edit right. */
  private const array PERMISSIONS = ['visibility', 'editing', 'organization'];

  /** What a run or a new calculation writes on what is there: no change of an application administrator's. */
  private const array OUTCOMES = [
    CaptureSchedule::class => ['lastStatus', 'lastMessage', 'lastRunAt', 'nextRunAt', 'lastSnapshot', 'lastGroupSnapshot', 'updatedAt'],
    Comparison::class => ['mainData', 'revertData', 'ignoredDifferences', 'breakingChanges', 'updatedAt'],
  ];

  public function __construct(private readonly CollectionAccess $access)
  {
  }

  public function onFlush(OnFlushEventArgs $event): void
  {
    $unitOfWork = $event->getObjectManager()->getUnitOfWork();
    foreach ([
      ...$unitOfWork->getScheduledEntityInsertions(),
      ...$unitOfWork->getScheduledEntityUpdates(),
      ...$unitOfWork->getScheduledEntityDeletions(),
    ] as $entity) {
      if ($entity instanceof Snapshot && $unitOfWork->isScheduledForInsert($entity)) {
        $this->access->denyUnlessCapturable($entity);
      } elseif ($entity instanceof Restrictable && $unitOfWork->isScheduledForUpdate($entity)
        && self::onlyPermissions(array_keys($unitOfWork->getEntityChangeSet($entity)))) {
        if (!$this->access->canManagePermissions($entity)) {
          $this->access->denyUnlessEditable($entity);
          throw new ReadOnlyException((string) $entity, ReadOnlyException::RESTRICTED);
        }
      } elseif ($entity instanceof Environment || CollectionAccess::collectionOf($entity) !== null) {
        if (!$unitOfWork->isScheduledForUpdate($entity) || self::onlyOutcome($entity, $unitOfWork->getEntityChangeSet($entity))) {
          $this->access->denyUnlessActionable($entity);
        } else {
          $this->access->denyUnlessEditable($entity);
        }
      }
    }
    // The tags of a source change without the source: a relation of its own.
    foreach ([...$unitOfWork->getScheduledCollectionUpdates(), ...$unitOfWork->getScheduledCollectionDeletions()] as $collection) {
      $owner = $collection->getOwner();
      if ($owner instanceof Source && $collection->getMapping()->fieldName === 'tags' && !$unitOfWork->isScheduledForInsert($owner) && !$unitOfWork->isScheduledForDelete($owner)) {
        $this->access->denyUnlessEditable($owner);
      }
    }
  }

  /** @param array<string, array{mixed, mixed}> $changes */
  private static function onlyOutcome(object $entity, array $changes): bool
  {
    if ($entity instanceof CaptureScheduleRun || $entity instanceof WebJourneyRun || $entity instanceof ScenarioRun) {
      return true;
    }
    if ($entity instanceof SourceGroupSnapshot) {
      // Captured without an environment, it records its collection's default one.
      return ($changes['environment'][0] ?? null) === null && array_diff(array_keys($changes), ['environment', 'environmentName']) === [];
    }
    foreach (self::OUTCOMES as $class => $fields) {
      if ($entity instanceof $class) {
        return array_diff(array_keys($changes), $fields) === [];
      }
    }

    return false;
  }

  /** @param list<string> $fields */
  private static function onlyPermissions(array $fields): bool
  {
    return array_intersect($fields, self::PERMISSIONS) !== [] && array_diff($fields, self::PERMISSIONS, ['updatedAt']) === [];
  }
}
