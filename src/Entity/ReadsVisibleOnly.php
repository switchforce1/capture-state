<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\EntityNotFoundException;

/**
 * A capture or comparison a schedule or its run points to, null when the user may not see it: the
 * capture_access filter then finds nothing to load behind the reference.
 */
trait ReadsVisibleOnly
{
  /**
   * @template T of Snapshot|Comparison
   *
   * @param T|null $entity
   *
   * @return T|null
   */
  private static function visible(Snapshot|Comparison|null $entity): Snapshot|Comparison|null
  {
    try {
      $entity?->getCreatedAt();

      return $entity;
    } catch (EntityNotFoundException) {
      return null;
    }
  }
}
