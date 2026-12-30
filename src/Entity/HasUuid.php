<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * The public identifier of an entity, a random UUID (v4): the only one in URLs, links, forms, the API and
 * the MCP server. The id stays the primary key and the target of the foreign keys, never shown as an address.
 * The constructor of the entity calls initializeUuid().
 */
trait HasUuid
{
  #[ORM\Column(type: Types::GUID, unique: true)]
  private string $uuid;

  public function getUuid(): string
  {
    return $this->uuid;
  }

  private function initializeUuid(): void
  {
    $this->uuid = Uuid::v4()->toRfc4122();
  }
}
