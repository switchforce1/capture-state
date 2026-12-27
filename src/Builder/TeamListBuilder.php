<?php

declare(strict_types=1);

namespace App\Builder;

use App\Entity\Team;
use App\EventSubscriber\PageSizeSubscriber;
use App\Organization\OrganizationRoles;
use App\Repository\SourceGroupRepository;
use App\Repository\TeamMemberRepository;

/**
 * The two lists of a group's page, its members and its collections, for the URL's criteria. Each holds
 * its own under its name: members[filters][email][value], members[sort][role], collections[page]...,
 * as assets/js/admin/datatable.js expects. Anything unknown is ignored.
 */
final class TeamListBuilder
{
  public const string MEMBERS = 'members';
  public const string COLLECTIONS = 'collections';

  private const int DEFAULT_SIZE = 20;
  private const int MAX_VALUE = 180;

  public function __construct(
    private readonly TeamMemberRepository $members,
    private readonly SourceGroupRepository $collections,
  ) {
  }

  /**
   * @param array<string, mixed> $query
   *
   * @return array<string, mixed> see page()
   */
  public function members(Team $team, array $query): array
  {
    $criteria = self::criteria($query)[self::MEMBERS] ?? [];
    $email = $criteria['filters']['email']['value'] ?? '';
    $role = $criteria['filters']['role']['value'] ?? null;

    return self::page(
      $criteria,
      'email',
      $this->members->count($team, $email, $role),
      fn (string $sort, bool $descending, int $limit, int $offset): array => $this->members->search($team, $email, $role, $sort, $descending, $limit, $offset),
    );
  }

  /**
   * @param array<string, mixed> $query
   *
   * @return array<string, mixed> see page()
   */
  public function collections(Team $team, array $query): array
  {
    $criteria = self::criteria($query)[self::COLLECTIONS] ?? [];
    $name = $criteria['filters']['name']['value'] ?? '';

    return self::page(
      $criteria,
      'name',
      $this->collections->countOfTeam($team, $name),
      fn (string $sort, bool $descending, int $limit, int $offset): array => $this->collections->searchOfTeam($team, $name, $sort, $descending, $limit, $offset),
    );
  }

  /**
   * The valid criteria of a query string, by list, and nothing else: safe to put back in a URL.
   *
   * @param array<string, mixed> $query
   *
   * @return array<string, array<string, mixed>>
   */
  public static function criteria(array $query): array
  {
    return array_filter([
      self::COLLECTIONS => self::listCriteria($query[self::COLLECTIONS] ?? null, ['name'], array_keys(SourceGroupRepository::TEAM_SORTS)),
      self::MEMBERS => self::listCriteria($query[self::MEMBERS] ?? null, ['email', 'role'], array_keys(TeamMemberRepository::SORTS)),
    ]);
  }

  /**
   * @param list<string> $filters
   * @param list<string> $sorts
   *
   * @return array<string, mixed>
   */
  private static function listCriteria(mixed $query, array $filters, array $sorts): array
  {
    if (!is_array($query)) {
      return [];
    }
    $criteria = [];
    foreach ($filters as $filter) {
      $value = is_array($query['filters'] ?? null) && is_array($query['filters'][$filter] ?? null) ? $query['filters'][$filter]['value'] ?? null : null;
      $value = is_string($value) ? mb_substr(trim($value), 0, self::MAX_VALUE) : '';
      if ($value !== '' && ($filter !== 'role' || OrganizationRoles::isValid($value))) {
        $criteria['filters'][$filter]['value'] = $value;
      }
    }
    $sort = is_array($query['sort'] ?? null) ? $query['sort'] : [];
    $column = array_key_first($sort);
    if (in_array($column, $sorts, true) && in_array($sort[$column], ['ASC', 'DESC'], true)) {
      $criteria['sort'] = [$column => $sort[$column]];
    }
    $size = is_scalar($query[PageSizeSubscriber::PARAMETER] ?? null) ? (int) $query[PageSizeSubscriber::PARAMETER] : 0;
    if (in_array($size, PageSizeSubscriber::SIZES, true)) {
      $criteria[PageSizeSubscriber::PARAMETER] = $size;
    }
    $page = is_scalar($query['page'] ?? null) ? (int) $query['page'] : 1;
    if ($page > 1) {
      $criteria['page'] = $page;
    }

    return $criteria;
  }

  /**
   * @param array<string, mixed> $criteria
   * @param callable(string, bool, int, int): list<array<string, mixed>> $search
   *
   * @return array{
   *   rows: list<array<string, mixed>>, total: int, page: int, pages: int, size: int, first: int, last: int,
   *   filters: array<string, string>, sort: string, descending: bool,
   * }
   */
  private static function page(array $criteria, string $defaultSort, int $total, callable $search): array
  {
    $sort = array_key_first($criteria['sort'] ?? [$defaultSort => 'ASC']);
    $descending = ($criteria['sort'][$sort] ?? 'ASC') === 'DESC';
    $size = $criteria[PageSizeSubscriber::PARAMETER] ?? self::DEFAULT_SIZE;
    $pages = max(1, (int) ceil($total / $size));
    // Removing the last row of the last page leads to the page before.
    $page = min($criteria['page'] ?? 1, $pages);
    $offset = ($page - 1) * $size;
    $rows = $search($sort, $descending, $size, $offset);

    return [
      'rows' => $rows,
      'total' => $total,
      'page' => $page,
      'pages' => $pages,
      'size' => $size,
      'first' => $total === 0 ? 0 : $offset + 1,
      'last' => $offset + count($rows),
      'filters' => array_map(static fn (array $filter): string => $filter['value'], $criteria['filters'] ?? []),
      'sort' => $sort,
      'descending' => $descending,
    ];
  }
}
