<?php

declare(strict_types=1);

namespace App\Repository;

use App\Identifier\Uuids;
use Doctrine\DBAL\LockMode;

/**
 * find() by the UUID of the URLs as well as by the id: EasyAdmin and the entity lists of the forms look up
 * what the browser sent this way. A UUID is a query, so it always goes through the capture_access filter.
 */
trait FindsByUuid
{
  public function find(mixed $id, LockMode|int|null $lockMode = null, ?int $lockVersion = null): ?object
  {
    if (Uuids::isValid($id)) {
      return $this->findOneBy(['uuid' => $id]);
    }

    // PostgreSQL refuses to compare an id with any other text.
    return is_string($id) && preg_match('/^\d{1,18}$/D', $id) !== 1 ? null : parent::find($id, $lockMode, $lockVersion);
  }
}
