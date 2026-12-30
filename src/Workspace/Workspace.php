<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Entity\CaptureSchedule;
use App\Entity\Comparison;
use App\Entity\Environment;
use App\Entity\Organization;
use App\Entity\Scenario;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceFolder;
use App\Entity\SourceGroup;
use App\Entity\SourceGroupComparison;
use App\Entity\SourceGroupSnapshot;
use App\Entity\Tag;
use App\Entity\User;
use App\Entity\WebJourney;
use App\Identifier\Uuids;
use App\Repository\EnvironmentRepository;
use App\Repository\OrganizationRepository;
use App\Repository\WorkspaceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What the signed-in user works in: an organization and an environment, both optional, chosen in the
 * header of the admin. It narrows the lists, the home page and the choices of the forms, never what the
 * user has access to (App\Security\CaptureAccessFilter): a link to anything else they see still opens.
 * That is why it is applied to chosen queries by restrict() and not by an SQL filter, which would also
 * break the links from an element to another organization's.
 *
 * It only exists in the pages of the admin: the API, the MCP server and the workers see everything.
 */
final class Workspace implements ResetInterface
{
  /** Elements a URL may name, by parameter (?source=, ?filters[source]…): their page shows them wherever they are. */
  private const array NAMED = [
    'sourceGroup' => SourceGroup::class,
    'folder' => SourceFolder::class,
    'source' => Source::class,
    'journey' => WebJourney::class,
    'webJourney' => WebJourney::class,
    'scenario' => Scenario::class,
    'sourceGroupSnapshot' => SourceGroupSnapshot::class,
  ];

  /** @var array{organizations: list<Organization>, environments: list<Environment>, organization: ?Organization, environment: ?Environment}|null */
  private ?array $state = null;
  private ?bool $elsewhere = null;

  public function __construct(
    private readonly WorkspaceRepository $choices,
    private readonly OrganizationRepository $organizations,
    private readonly EnvironmentRepository $environments,
    private readonly EntityManagerInterface $entityManager,
    private readonly Security $security,
    private readonly RequestStack $requests,
  ) {
  }

  /** The chosen organization, null for all of them or outside the admin. */
  public function organization(): ?Organization
  {
    return $this->state()['organization'];
  }

  /** The chosen environment, null for all of them or outside the admin. */
  public function environment(): ?Environment
  {
    return $this->state()['environment'];
  }

  /** @return list<Organization> those the user may choose */
  public function organizations(): array
  {
    return $this->state()['organizations'];
  }

  /** @return list<Environment> those the user may choose with the current organization */
  public function environments(): array
  {
    return $this->state()['environments'];
  }

  /** The current environment, for a new request of the source: null when it belongs to another organization. */
  public function environmentFor(Source $source): ?Environment
  {
    $environment = $this->environment();

    return $environment !== null && self::usableIn($environment, $source->getSourceGroup()?->getOrganization()) ? $environment : null;
  }

  /**
   * Remembers the choice. An organization or an environment the user may not choose is left out, as is
   * an environment of another organization than the chosen one.
   */
  public function choose(User $user, string $organizationUuid, string $environmentUuid): void
  {
    $chosen = $this->resolve($user, static fn (Organization|Environment $choice): bool => in_array($choice->getUuid(), [$organizationUuid, $environmentUuid], true));
    $this->choices->save((int) $user->getId(), $chosen['organization']?->getId(), $chosen['environment']?->getId());
    $this->reset();
  }

  /**
   * Keeps what belongs to the organization and, for captures and comparisons, to the environment. The
   * user's own tags and environments, which any organization may use, stay. Other entities are untouched.
   */
  public function restrict(QueryBuilder $query): QueryBuilder
  {
    return $this->isElsewhere() ? $query : $this->narrow($query);
  }

  /**
   * Whether the page is about an element outside the workspace, named in its URL: a list or a form opened
   * from that element then shows it, rather than nothing.
   */
  public function isElsewhere(): bool
  {
    if ($this->elsewhere !== null) {
      return $this->elsewhere;
    }
    if ($this->organization() === null && $this->environment() === null) {
      return $this->elsewhere = false;
    }
    $query = $this->requests->getMainRequest()?->query->all() ?? [];
    foreach (self::NAMED as $name => $class) {
      $filter = $query['filters'][$name] ?? null;
      foreach ([$query[$name] ?? null, is_array($filter) ? $filter['value'] ?? null : $filter] as $value) {
        foreach (array_filter(is_array($value) ? $value : [$value], Uuids::isValid(...)) as $uuid) {
          if (!$this->contains($class, $uuid)) {
            return $this->elsewhere = true;
          }
        }
      }
    }

    return $this->elsewhere = false;
  }

  /**
   * @param class-string $class
   * @param int|string $id the id or the UUID
   */
  public function contains(string $class, int|string $id): bool
  {
    $query = $this->entityManager->createQueryBuilder()->select('COUNT(e.id)')->from($class, 'e')->andWhere(is_int($id) ? 'e.id = :ws_id' : 'e.uuid = :ws_id')->setParameter('ws_id', $id);

    return (int) $this->narrow($query)->getQuery()->getSingleScalarResult() > 0;
  }

  public function reset(): void
  {
    $this->state = null;
    $this->elsewhere = null;
  }

  private function narrow(QueryBuilder $query): QueryBuilder
  {
    $alias = $query->getRootAliases()[0];
    $class = $this->entityManager->getClassMetadata($query->getRootEntities()[0])->getName();
    if ($this->organization() !== null) {
      $this->narrowToOrganization($query, $alias, $class, $this->organization());
    }
    if ($this->environment() !== null) {
      $this->narrowToEnvironment($query, $alias, $class, $this->environment());
    }

    return $query;
  }

  private function narrowToOrganization(QueryBuilder $query, string $alias, string $class, Organization $organization): void
  {
    // From the entity to its collection. All to one: no row is repeated.
    $path = match ($class) {
      Source::class, SourceFolder::class, SourceGroupSnapshot::class, Scenario::class => ['sourceGroup'],
      Snapshot::class, Comparison::class, WebJourney::class => ['source', 'sourceGroup'],
      SourceGroupComparison::class => ['sourceGroupSnapshot1', 'sourceGroup'],
      default => null,
    };
    $condition = match (true) {
      $class === SourceGroup::class => "$alias.organization = :ws_organization",
      $class === Tag::class, $class === Environment::class => "($alias.organization = :ws_organization OR $alias.organization IS NULL)",
      $path !== null => self::join($query, $alias, 'ws_', ...$path).'.organization = :ws_organization',
      // Its target only: the source it is compared with may be another organization's.
      $class === CaptureSchedule::class => '('.implode(' OR ', array_map(static fn (string $group): string => "$group.organization = :ws_organization", [
        self::join($query, $alias, 'ws_collection_', 'sourceGroup'),
        self::join($query, $alias, 'ws_source_', 'source', 'sourceGroup'),
        self::join($query, $alias, 'ws_journey_', 'webJourney', 'source', 'sourceGroup'),
        self::join($query, $alias, 'ws_scenario_', 'scenario', 'sourceGroup'),
      ])).')',
      default => null,
    };
    if ($condition !== null) {
      $query->andWhere($condition)->setParameter('ws_organization', $organization);
    }
  }

  private function narrowToEnvironment(QueryBuilder $query, string $alias, string $class, Environment $environment): void
  {
    // A comparison of two environments belongs to both.
    $sides = match ($class) {
      Snapshot::class, SourceGroupSnapshot::class => [$alias],
      Comparison::class => [self::join($query, $alias, 'ws_first_', 'snapshot1'), self::join($query, $alias, 'ws_second_', 'snapshot2')],
      SourceGroupComparison::class => [self::join($query, $alias, 'ws_first_', 'sourceGroupSnapshot1'), self::join($query, $alias, 'ws_second_', 'sourceGroupSnapshot2')],
      default => [],
    };
    if ($sides !== []) {
      $query->andWhere('('.implode(' OR ', array_map(static fn (string $side): string => "$side.environment = :ws_environment", $sides)).')')
        ->setParameter('ws_environment', $environment);
    }
  }

  /** @return string the alias of the last association */
  private static function join(QueryBuilder $query, string $alias, string $prefix, string ...$associations): string
  {
    foreach ($associations as $association) {
      $query->leftJoin("$alias.$association", $prefix.$association);
      $alias = $prefix.$association;
    }

    return $alias;
  }

  /** @return array{organizations: list<Organization>, environments: list<Environment>, organization: ?Organization, environment: ?Environment} */
  private function state(): array
  {
    if ($this->state !== null) {
      return $this->state;
    }
    $request = $this->requests->getMainRequest();
    $user = $request !== null && self::isAdmin($request) ? $this->security->getUser() : null;
    if (!$user instanceof User || $user->getId() === null) {
      return $this->state = ['organizations' => [], 'environments' => [], 'organization' => null, 'environment' => null];
    }
    $chosen = $this->choices->find($user->getId());

    return $this->state = $this->resolve($user, static fn (Organization|Environment $choice): bool => $choice->getId() === $chosen[$choice instanceof Organization ? 'organization' : 'environment']);
  }

  /**
   * @param \Closure(Organization|Environment): bool $isChosen
   *
   * @return array{organizations: list<Organization>, environments: list<Environment>, organization: ?Organization, environment: ?Environment}
   */
  private function resolve(User $user, \Closure $isChosen): array
  {
    $organizations = $this->organizations->selectableBy($user);
    $organization = array_find($organizations, $isChosen);
    $environments = array_values(array_filter(
      $this->environments->visible($user),
      static fn (Environment $environment): bool => $organization === null || self::usableIn($environment, $organization),
    ));

    return [
      'organizations' => $organizations,
      'environments' => $environments,
      'organization' => $organization,
      'environment' => array_find($environments, $isChosen),
    ];
  }

  /** Any organization's collections may use an environment of its user's own. */
  private static function usableIn(Environment $environment, ?Organization $organization): bool
  {
    return $environment->getOrganization() === null || $environment->getOrganization() === $organization;
  }

  private static function isAdmin(Request $request): bool
  {
    return preg_match('~^/admin(?:/|$)~', $request->getPathInfo()) === 1;
  }
}
