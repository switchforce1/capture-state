<?php

declare(strict_types=1);

namespace App\Audit;

use App\Entity\CaptureSchedule;
use App\Entity\Source;
use App\Entity\SourceGroup;
use App\Entity\User;
use App\Organization\CollectionAccess;
use App\Permission\Permissions;
use App\Permission\Scope;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * Records in the audit log the sources, collections and schedules a signed-in user creates, changes
 * or deletes, through the admin, the API or the MCP server. Only the names of the changed fields are
 * kept, never their values, since a source's request holds secrets. What the worker does (runs,
 * next run dates) has no user and is not recorded, nor are fields that only bookkeeping changes.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class AuditSubscriber implements ResetInterface
{
  /** Fields a change of which alone is not worth an entry. */
  private const array IGNORED = [
    'updatedAt', 'createdAt', 'nextRunAt', 'lastRunAt', 'lastStatus', 'lastMessage', 'lastSnapshot', 'lastGroupSnapshot', 'aiLocale',
    // Recorded as permissions.changed, with the groups, which are not fields.
    'visibility', 'editing', 'organization',
  ];

  /** @var list<array{string, object, ?int, ?string, ?int, ?array<string, mixed>}> action, entity, id, label, organization, changes */
  private array $pending = [];

  public function __construct(
    private readonly AuditLog $audit,
    private readonly Security $security,
  ) {
  }

  public function onFlush(OnFlushEventArgs $event): void
  {
    if (!$this->security->getUser() instanceof User) {
      return;
    }
    $unitOfWork = $event->getObjectManager()->getUnitOfWork();
    foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
      $this->collect($entity, 'created', null);
    }
    foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
      $fields = array_values(array_diff(array_keys($unitOfWork->getEntityChangeSet($entity)), self::IGNORED));
      if ($fields !== []) {
        $this->collect($entity, 'updated', ['fields' => $fields]);
      }
    }
    foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
      // Its id is gone after the flush.
      $this->collect($entity, 'deleted', null, $entity->getId());
    }
  }

  public function postFlush(PostFlushEventArgs $event): void
  {
    $pending = $this->pending;
    $this->pending = [];
    foreach ($pending as [$action, $entity, $id, $label, $organization, $changes]) {
      $this->audit->record($action, self::type($entity), $id ?? $entity->getId(), $label, $organization, $changes);
    }
  }

  public function reset(): void
  {
    $this->pending = [];
  }

  /** @param array<string, mixed>|null $changes */
  private function collect(object $entity, string $verb, ?array $changes, ?int $id = null): void
  {
    $type = match (true) {
      $entity instanceof Source => 'source',
      $entity instanceof SourceGroup => 'collection',
      $entity instanceof CaptureSchedule => 'schedule',
      default => null,
    };
    if ($type === null) {
      return;
    }
    $label = match (true) {
      $entity instanceof Source => $entity->getLabel(),
      $entity instanceof SourceGroup, $entity instanceof CaptureSchedule => $entity->getName(),
    };
    $this->pending[] = ["$type.$verb", $entity, $id, $label, self::organizationOf($entity), $changes];
  }

  /** Its organization, whose administrators read the entry; none for a source, or its schedule, that its owner keeps private. */
  private static function organizationOf(object $entity): ?int
  {
    $source = $entity instanceof CaptureSchedule ? $entity->getSource() : $entity;
    if ($source instanceof Source && Permissions::visibility($source)['scope'] === Scope::PRIVATE) {
      return null;
    }

    return CollectionAccess::collectionOf($entity)?->getOrganization()?->getId();
  }

  private static function type(object $entity): string
  {
    return match (true) {
      $entity instanceof Source => 'source',
      $entity instanceof SourceGroup => 'collection',
      default => 'schedule',
    };
  }
}
