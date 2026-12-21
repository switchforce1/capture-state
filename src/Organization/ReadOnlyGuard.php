<?php

declare(strict_types=1);

namespace App\Organization;

use App\Entity\Environment;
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
      if ($entity instanceof Environment || CollectionAccess::collectionOf($entity) !== null) {
        $this->access->denyUnlessEditable($entity);
      }
    }
  }
}
