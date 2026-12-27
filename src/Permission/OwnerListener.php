<?php

declare(strict_types=1);

namespace App\Permission;

use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\SecurityBundle\Security;

/** A new source or capture is the signed-in user's, whichever way it is made; the worker sets the schedule's owner. */
#[AsDoctrineListener(event: Events::prePersist)]
final class OwnerListener
{
  public function __construct(private readonly Security $security)
  {
  }

  public function prePersist(PrePersistEventArgs $event): void
  {
    $entity = $event->getObject();
    if (($entity instanceof Source || $entity instanceof Snapshot) && $entity->getOwner() === null) {
      $user = $this->security->getUser();
      if ($user instanceof User) {
        $entity->setOwner($user);
      }
    }
  }
}
