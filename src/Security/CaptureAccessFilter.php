<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\CaptureSchedule;
use App\Entity\Comparison;
use App\Entity\Environment;
use App\Entity\Scenario;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceFolder;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\Tag;
use App\Entity\WebJourney;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

/**
 * What the signed-in user sees of the collections and all they hold. An application administrator sees every
 * collection (administrator()); OrganizationRoles and Permissions keep them from changing those of others.
 */
final class CaptureAccessFilter extends SQLFilter
{
  public function addFilterConstraint(ClassMetadata $targetEntity, string $alias): string
  {
    return match ($targetEntity->getName()) {
      SourceGroup::class => $this->sourceGroupAccess($alias),
      Source::class => $this->sourceAccess($alias),
      SourceGroupSnapshot::class, SourceFolder::class => $this->accessibleGroup("$alias.source_group_id"),
      Environment::class => $this->environmentAccess($alias),
      // Its runs and screenshots are outside the filter: they are reached through the journey.
      WebJourney::class => $this->accessibleSource("$alias.source_id"),
      // A schedule targets a collection, a single source or a journey, the others are null.
      // The source it is compared with must be accessible too, like both captures of a comparison.
      CaptureSchedule::class => '('.$this->accessibleGroup("$alias.source_group_id")
        .' OR '.$this->accessibleSource("$alias.source_id")
        ." OR EXISTS (SELECT 1 FROM web_journey access_journey WHERE access_journey.id = $alias.web_journey_id AND "
        .$this->accessibleSource('access_journey.source_id').')'
        ." OR EXISTS (SELECT 1 FROM scenario access_scenario WHERE access_scenario.id = $alias.scenario_id AND "
        .$this->scenarioAccess('access_scenario').'))'
        ." AND ($alias.compared_source_id IS NULL OR ".$this->accessibleSource("$alias.compared_source_id").')',
      // Its steps and runs are outside the filter: they are reached through the scenario.
      Scenario::class => $this->scenarioAccess($alias),
      Snapshot::class => $this->snapshotAccess($alias),
      Comparison::class => $this->accessibleSource("$alias.source_id")
        .' AND '.$this->accessibleSnapshot("$alias.snapshot1_id")
        .' AND '.$this->accessibleSnapshot("$alias.snapshot2_id"),
      SourceGroupComparison::class => $this->accessibleGroupSnapshot("$alias.source_group_snapshot1_id")
        .' AND '.$this->accessibleGroupSnapshot("$alias.source_group_snapshot2_id"),
      // Those the user may use, see App\Tag\TagAccess, and those of the sources they see.
      Tag::class => $this->sharedAccess($alias, "access_member.team_id = $alias.team_id", "$alias.team_id IS NULL")
        ." OR ($alias.origin = 'administrator' AND $alias.organization_id IS NULL)"
        ." OR EXISTS (SELECT 1 FROM source_tag access_tag WHERE access_tag.tag_id = $alias.id AND "
        .$this->accessibleSource('access_tag.source_id').')',
      default => '',
    };
  }

  private function sourceGroupAccess(string $alias): string
  {
    $shared = "SELECT access_shared.team_id FROM source_group_team access_shared WHERE access_shared.source_group_id = $alias.id";

    return $this->sharedAccess($alias, "access_member.team_id IN ($shared)", "NOT EXISTS ($shared)").' OR '.$this->administrator();
  }

  private function administrator(): string
  {
    return 'EXISTS (SELECT 1 FROM app_user access_user WHERE access_user.id = '.$this->getParameter('user_id').' AND access_user.administrator)';
  }

  /** Its owner, the organization's, and the members of its groups or, without any, of the whole organization. */
  private function sharedAccess(string $alias, string $inTeams, string $withoutTeam): string
  {
    $userId = $this->getParameter('user_id');

    return "$alias.owner_id = $userId OR EXISTS (
      SELECT 1 FROM organization access_org
      WHERE access_org.id = $alias.organization_id AND (
        access_org.owner_id = $userId OR EXISTS (
          SELECT 1 FROM team_member access_member
          WHERE $inTeams AND access_member.user_id = $userId
        ) OR ($withoutTeam AND (
          EXISTS (
            SELECT 1 FROM organization_member access_org_member
            WHERE access_org_member.organization_id = access_org.id AND access_org_member.user_id = $userId
          ) OR EXISTS (
            SELECT 1 FROM team access_team JOIN team_member access_org_team_member ON access_org_team_member.team_id = access_team.id
            WHERE access_team.organization_id = access_org.id AND access_org_team_member.user_id = $userId
          )
        ))
      )
    )";
  }

  /**
   * A scenario: its collection, and the source of each step, like both sources of
   * a schedule comparing them. A step whose journey or source was deleted has none.
   */
  private function scenarioAccess(string $alias): string
  {
    $stepSource = 'COALESCE(access_step.source_id, access_step_journey.source_id)';

    return $this->accessibleGroup("$alias.source_group_id")
      .' AND '.$this->restriction($alias, 'scenario', "SELECT access_owned.owner_id FROM source_group access_owned WHERE access_owned.id = $alias.source_group_id")
      ." AND NOT EXISTS (SELECT 1 FROM scenario_step access_step"
      .' LEFT JOIN web_journey access_step_journey ON access_step_journey.id = access_step.journey_id'
      ." WHERE access_step.scenario_id = $alias.id AND $stepSource IS NOT NULL AND NOT "
      .$this->accessibleSource($stepSource).')';
  }

  private function accessibleGroup(string $groupId): string
  {
    return "EXISTS (SELECT 1 FROM source_group access_group WHERE access_group.id = $groupId AND ("
      .$this->sourceGroupAccess('access_group').'))';
  }

  /**
   * An environment: shared with the user like a collection (its owner, organization
   * and group; application administrators for any organization's), or used by what they see (the default of a collection, a capture,
   * a collection capture, a schedule), so that following those never fails. Only
   * shared ones are offered, listed or edited: see EnvironmentRepository::sharedWith().
   */
  private function environmentAccess(string $alias): string
  {
    return '('.$this->sharedAccess($alias, "access_member.team_id = $alias.team_id", "$alias.team_id IS NULL")
      ." OR ($alias.organization_id IS NOT NULL AND ".$this->administrator().')'
      ." OR EXISTS (SELECT 1 FROM source_group env_group WHERE env_group.default_environment_id = $alias.id AND (".$this->sourceGroupAccess('env_group').'))'
      ." OR EXISTS (SELECT 1 FROM source_group_snapshot env_group_snapshot WHERE env_group_snapshot.environment_id = $alias.id AND ".$this->accessibleGroup('env_group_snapshot.source_group_id').')'
      ." OR EXISTS (SELECT 1 FROM snapshot env_snapshot WHERE env_snapshot.environment_id = $alias.id AND ".$this->accessibleSource('env_snapshot.source_id').')'
      ." OR EXISTS (SELECT 1 FROM capture_schedule env_schedule WHERE (env_schedule.environment_id = $alias.id OR env_schedule.compared_environment_id = $alias.id) AND ("
      .$this->accessibleGroup('env_schedule.source_group_id').' OR '.$this->accessibleSource('env_schedule.source_id').')))';
  }

  private function accessibleSource(string $sourceId): string
  {
    return "EXISTS (SELECT 1 FROM source access_source WHERE access_source.id = $sourceId AND "
      .$this->sourceAccess('access_source').')';
  }

  private function sourceAccess(string $alias): string
  {
    return $this->accessibleGroup("$alias.source_group_id")
      .' AND '.$this->restriction($alias, 'source', "SELECT access_owned.owner_id FROM source_group access_owned WHERE access_owned.id = $alias.source_group_id");
  }

  /**
   * What a source, a capture or a scenario adds to what it inherits: nothing, some groups (with the owner of
   * its organization) or its owner, who is its collection's ($collectionOwner) when it has none. In step
   * with App\Permission\Permissions::passes().
   */
  private function restriction(string $alias, string $table, string $collectionOwner): string
  {
    $userId = $this->getParameter('user_id');

    return "($alias.visibility = 'inherit' OR ".$this->administrator()." OR COALESCE($alias.owner_id, ($collectionOwner)) = $userId OR ($alias.visibility = 'team' AND EXISTS (
      SELECT 1 FROM team access_scope JOIN organization access_scope_org ON access_scope_org.id = access_scope.organization_id
      WHERE access_scope.id IN (SELECT access_scope_link.team_id FROM {$table}_visibility_team access_scope_link WHERE access_scope_link.{$table}_id = $alias.id) AND (access_scope_org.owner_id = $userId OR EXISTS (
        SELECT 1 FROM team_member access_scope_member WHERE access_scope_member.team_id = access_scope.id AND access_scope_member.user_id = $userId
      ))
    )))";
  }

  private function accessibleGroupSnapshot(string $snapshotId): string
  {
    return "EXISTS (SELECT 1 FROM source_group_snapshot access_group_snapshot WHERE access_group_snapshot.id = $snapshotId AND "
      .$this->accessibleGroup('access_group_snapshot.source_group_id').')';
  }

  private function snapshotAccess(string $alias): string
  {
    return $this->accessibleSource("$alias.source_id")
      .' AND '.$this->restriction($alias, 'snapshot', "SELECT access_owned.owner_id FROM source_group access_owned JOIN source access_owned_source ON access_owned_source.source_group_id = access_owned.id WHERE access_owned_source.id = $alias.source_id")
      ." AND ($alias.source_group_snapshot_id IS NULL OR "
      .$this->accessibleGroupSnapshot("$alias.source_group_snapshot_id").')';
  }

  private function accessibleSnapshot(string $snapshotId): string
  {
    return "EXISTS (SELECT 1 FROM snapshot access_snapshot WHERE access_snapshot.id = $snapshotId AND "
      .$this->snapshotAccess('access_snapshot').')';
  }
}
