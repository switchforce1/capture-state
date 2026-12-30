<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\WebJourney;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<WebJourney> */
class WebJourneyRepository extends ServiceEntityRepository
{
  use FindsByUuid;

  public function __construct(ManagerRegistry $registry)
  {
    parent::__construct($registry, WebJourney::class);
  }
}
