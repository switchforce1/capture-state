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
use Symfony\Bundle\SecurityBundle\Security;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * Whether the signed-in user may change something, from the role they hold on its collection
 * (OrganizationRoles). Called before an action sends requests (captures, endpoint tests), and by
 * ReadOnlyGuard on every flush, so that the admin, the API and the MCP server refuse the same
 * changes. Without a signed-in user (the worker, commands), nothing is refused here.
 */
final class CollectionAccess
{
  public function __construct(
    private readonly OrganizationRoles $roles,
    private readonly Security $security,
  ) {
  }

  /** @throws ReadOnlyException when the user only reads what $subject belongs to */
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
    $group = self::collectionOf($subject);
    if ($group !== null && $this->roles->forCollection($user, $group) === OrganizationRoles::VIEWER) {
      throw new ReadOnlyException($group->getName());
    }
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
