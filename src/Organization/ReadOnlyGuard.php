<?php

declare(strict_types=1);

namespace App\Organization;

use App\Entity\Environment;
use App\Entity\Snapshot;
use App\Permission\Restrictable;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * Refuses, on flush, any change a viewer would make to what their collection holds (and to an
 * environment shared with them as a viewer): the last check, behind the admin's buttons and the
 * early checks of actions, whatever path the change took.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class ReadOnlyGuard
{
  /** What App\Permission\PermissionEditor changes, by who may, even without the edit right. */
  private const array PERMISSIONS = ['visibility', 'visibilityTeam', 'editing', 'editingTeam', 'organization', 'team'];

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
        $this->access->denyUnlessEditable($entity);
      }
    }
  }

  /** @param list<string> $fields */
  private static function onlyPermissions(array $fields): bool
  {
    return array_intersect($fields, self::PERMISSIONS) !== [] && array_diff($fields, self::PERMISSIONS, ['updatedAt']) === [];
  }
}
