<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SourceFolder;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Folders of collections, through the capture_access filter by their collection.
 *
 * @extends ServiceEntityRepository<SourceFolder>
 */
class SourceFolderRepository extends ServiceEntityRepository
{
  use FindsByUuid;

  public function __construct(ManagerRegistry $registry)
  {
    parent::__construct($registry, SourceFolder::class);
  }
}
