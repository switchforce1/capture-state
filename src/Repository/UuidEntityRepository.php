<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\ORM\EntityRepository;

/**
 * The repository of the entities without their own, see config/packages/doctrine.yaml.
 *
 * @template T of object
 *
 * @extends EntityRepository<T>
 */
class UuidEntityRepository extends EntityRepository
{
  use FindsByUuid;
}
