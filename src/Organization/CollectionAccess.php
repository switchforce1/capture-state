<?php

declare(strict_types=1);

namespace App\Organization;

use App\Entity\CaptureSchedule;
use App\Entity\CaptureScheduleRun;
use App\Entity\Comparison;
use App\Entity\Environment;
use App\Entity\Scenario;
use App\Entity\ScenarioRun;
use App\Entity\ScenarioStep;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceFolder;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\User;
use App\Entity\WebJourney;
use App\Entity\WebJourneyRun;
use App\Permission\Permissions;
use App\Permission\Restrictable;
use Symfony\Bundle\SecurityBundle\Security;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * Whether the signed-in user may change something, from the role they hold on its collection
 * (OrganizationRoles) and the edit rights of the element (App\Permission\Permissions). Called before an action sends requests (captures, endpoint tests), and by
 * ReadOnlyGuard on every flush, so that the admin, the API and the MCP server refuse the same
 * changes. Without a signed-in user (the worker, commands), nothing is refused here.
 */
final class CollectionAccess
{
  public function __construct(
    private readonly OrganizationRoles $roles,
    private readonly Security $security,
    private readonly Permissions $permissions,
  ) {
  }

  /**
   * To capture, test, run, compare, create or delete: whoever may edit, and application administrators
   * everywhere. Changing what is there needs denyUnlessEditable().
   *
   * @throws ReadOnlyException when the user only reads what $subject belongs to
   */
  public function denyUnlessActionable(object $subject): void
  {
    if (!$this->isAdministrator()) {
      $this->denyUnlessEditable($subject);
    }
  }

  public function isAdministrator(): bool
  {
    $user = $this->security->getUser();

    return $user instanceof User && $user->isAdministrator();
  }

  /** @throws ReadOnlyException when the user may not change $subject */
  public function denyUnlessEditable(object $subject): void
  {
    $user = $this->security->getUser();
    if (!$user instanceof User) {
      return;
    }
    if ($subject instanceof Environment) {
      if ($this->roles->forEnvironment($user, $subject) === OrganizationRoles::VIEWER) {
        throw new ReadOnlyException($subject->getName());
      }

      return;
    }
    if ($user->isAdministrator()) {
      // The schedules, scenarios and journeys they created stay theirs to change, whatever they target.
      if (($subject instanceof CaptureSchedule || $subject instanceof Scenario || $subject instanceof WebJourney) && $subject->getOwner() === $user) {
        return;
      }
      $element = self::elementOf($subject) ?? ($subject instanceof Comparison ? $subject->getSource() : null) ?? self::collectionOf($subject);
      if ($element !== null && !$this->permissions->isSharedWith($user, $element)) {
        throw new ReadOnlyException((string) $element, ReadOnlyException::ADMINISTRATOR);
      }
    }
    $group = self::collectionOf($subject);
    if ($group !== null && $this->roles->forCollection($user, $group) === OrganizationRoles::VIEWER) {
      throw new ReadOnlyException($group->getName());
    }
    $element = self::elementOf($subject) ?? $group;
    if ($element !== null && !$this->permissions->allowsEditing($user, $element)) {
      throw new ReadOnlyException((string) $element, ReadOnlyException::RESTRICTED);
    }
  }

  /**
   * A new capture, which SnapshotBuilder's callers allowed on what they captured: its collection only,
   * whose captures may hold sources the user sees without editing them.
   */
  public function denyUnlessCapturable(Snapshot $snapshot): void
  {
    $group = self::collectionOf($snapshot);
    if ($group !== null) {
      $this->denyUnlessActionable($group);
    }
  }

  /** Whether the user may change who sees and edits it. */
  public function canManagePermissions(Restrictable $element): bool
  {
    $user = $this->security->getUser();

    return !$user instanceof User || $this->permissions->canManage($user, $element);
  }

  /** The closest element with an edit right of its own; null for what follows the collection's, comparisons included. */
  private static function elementOf(object $entity): ?Restrictable
  {
    return match (true) {
      $entity instanceof Restrictable => $entity,
      $entity instanceof WebJourney => $entity->getSource(),
      $entity instanceof WebJourneyRun => $entity->getJourney()->getSource(),
      $entity instanceof ScenarioStep, $entity instanceof ScenarioRun => $entity->getScenario(),
      $entity instanceof CaptureSchedule => match (true) {
        $entity->isSourceTarget() => $entity->getSource(),
        $entity->isJourneyTarget() => $entity->getWebJourney()?->getSource(),
        $entity->isScenarioTarget() => $entity->getScenario(),
        default => $entity->getSourceGroup(),
      },
      $entity instanceof CaptureScheduleRun => self::elementOf($entity->getSchedule()),
      default => null,
    };
  }

  /** For the admin's buttons: false when the user only reads it. */
  public function canEdit(object $subject): bool
  {
    try {
      $this->denyUnlessEditable($subject);

      return true;
    } catch (ReadOnlyException) {
      return false;
    }
  }

  /** For the admin's buttons that capture, run or delete, see denyUnlessActionable(). */
  public function canAct(object $subject): bool
  {
    return $this->isAdministrator() || $this->canEdit($subject);
  }

  /** The collection an entity belongs to, null for what none holds. */
  public static function collectionOf(object $entity): ?SourceGroup
  {
    return match (true) {
      $entity instanceof SourceGroup => $entity,
      $entity instanceof Source, $entity instanceof SourceFolder, $entity instanceof SourceGroupSnapshot, $entity instanceof Scenario => $entity->getSourceGroup(),
      $entity instanceof Snapshot, $entity instanceof Comparison, $entity instanceof WebJourney => $entity->getSource()?->getSourceGroup(),
      $entity instanceof SourceGroupComparison => $entity->getSourceGroupSnapshot1()?->getSourceGroup(),
      $entity instanceof CaptureSchedule => $entity->getTargetGroup() ?? $entity->getWebJourney()?->getSource()?->getSourceGroup() ?? $entity->getScenario()?->getSourceGroup(),
      $entity instanceof CaptureScheduleRun => self::collectionOf($entity->getSchedule()),
      $entity instanceof WebJourneyRun => self::collectionOf($entity->getJourney()),
      $entity instanceof ScenarioStep => $entity->getScenario()?->getSourceGroup(),
      $entity instanceof ScenarioRun => $entity->getScenario()->getSourceGroup(),
      default => null,
    };
  }
}
