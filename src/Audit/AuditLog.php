<?php

declare(strict_types=1);

namespace App\Audit;

use App\Entity\Organization;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * The audit log (table audit_log, DBAL): who changed what, when and through which path (admin, api,
 * mcp). It records changes to sources, collections and schedules (AuditSubscriber, field names
 * only, never values), API tokens, organization members and roles, two-factor authentication, and accounts created with or
 * linked to Google.
 * Organization admins read the entries of their organizations, everyone their own, see
 * AuditController. Recording never fails the change it follows.
 */
final class AuditLog
{
  public const int PER_PAGE = 50;
  public const int RETENTION_DAYS = 365;

  public const string SOURCE_CREATED = 'source.created';
  public const string SOURCE_UPDATED = 'source.updated';
  public const string SOURCE_DELETED = 'source.deleted';
  public const string COLLECTION_CREATED = 'collection.created';
  public const string COLLECTION_UPDATED = 'collection.updated';
  public const string COLLECTION_DELETED = 'collection.deleted';
  public const string SCHEDULE_CREATED = 'schedule.created';
  public const string SCHEDULE_UPDATED = 'schedule.updated';
  public const string SCHEDULE_DELETED = 'schedule.deleted';
  public const string TOKEN_CREATED = 'api_token.created';
  public const string TOKEN_REVOKED = 'api_token.revoked';
  public const string MEMBER_ADDED = 'member.added';
  public const string MEMBER_REMOVED = 'member.removed';
  public const string MEMBER_ROLE = 'member.role_changed';
  public const string TWO_FACTOR_ENABLED = 'two_factor.enabled';
  public const string TWO_FACTOR_DISABLED = 'two_factor.disabled';
  public const string GOOGLE_REGISTERED = 'google.registered';
  public const string GOOGLE_LINKED = 'google.linked';

  public const array ACTIONS = [
    self::SOURCE_CREATED, self::SOURCE_UPDATED, self::SOURCE_DELETED,
    self::COLLECTION_CREATED, self::COLLECTION_UPDATED, self::COLLECTION_DELETED,
    self::SCHEDULE_CREATED, self::SCHEDULE_UPDATED, self::SCHEDULE_DELETED,
    self::TOKEN_CREATED, self::TOKEN_REVOKED,
    self::MEMBER_ADDED, self::MEMBER_REMOVED, self::MEMBER_ROLE,
    self::TWO_FACTOR_ENABLED, self::TWO_FACTOR_DISABLED,
    self::GOOGLE_REGISTERED, self::GOOGLE_LINKED,
  ];

  public function __construct(
    private readonly Connection $db,
    private readonly Security $security,
    private readonly RequestStack $requests,
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * @param array<string, mixed>|null $changes what changed: field names, or a role, never secret values
   * @param User|null $actor the signed-in user by default
   */
  public function record(string $action, string $subjectType, ?int $subjectId, ?string $label, Organization|int|null $organization = null, ?array $changes = null, ?User $actor = null): void
  {
    $actor ??= $this->security->getUser() instanceof User ? $this->security->getUser() : null;
    try {
      $this->db->insert('audit_log', [
        'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        'actor_id' => $actor?->getId(),
        'actor_email' => $actor?->getUserIdentifier(),
        'via' => $this->via(),
        'organization_id' => $organization instanceof Organization ? $organization->getId() : $organization,
        'action' => $action,
        'subject_type' => $subjectType,
        'subject_id' => $subjectId,
        'subject_label' => $label === null ? null : mb_substr($label, 0, 255),
        'changes' => $changes === null || $changes === [] ? null : json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      ]);
    } catch (\Throwable $error) {
      $this->logger->error('Audit entry not recorded: {message}', ['message' => $error->getMessage(), 'action' => $action]);
    }
  }

  /**
   * The entries the user may read, newest first: those of the organizations they administer
   * (owner, or admin role), and their own.
   *
   * @return array{entries: list<array<string, mixed>>, total: int}
   */
  public function readableBy(User $user, ?int $organizationId, int $page): array
  {
    $where = '(l.actor_id = :user OR l.organization_id IN ('.self::ADMINISTERED.'))';
    $params = ['user' => $user->getId()];
    if ($organizationId !== null) {
      $where .= ' AND l.organization_id = :organization';
      $params['organization'] = $organizationId;
    }
    $total = (int) $this->db->fetchOne("SELECT COUNT(*) FROM audit_log l WHERE $where", $params);
    $rows = $this->db->fetchAllAssociative(
      "SELECT l.id, l.created_at, l.actor_email, l.via, l.action, l.subject_type, l.subject_id, l.subject_label, l.changes, o.name AS organization
       FROM audit_log l LEFT JOIN organization o ON o.id = l.organization_id
       WHERE $where ORDER BY l.id DESC LIMIT :limit OFFSET :offset",
      $params + ['limit' => self::PER_PAGE, 'offset' => ($page - 1) * self::PER_PAGE],
      ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
    );

    return [
      'entries' => array_map(static fn (array $row): array => ['changes' => $row['changes'] === null ? [] : json_decode((string) $row['changes'], true)] + $row, $rows),
      'total' => $total,
    ];
  }

  /** @return array<int, string> the organizations the user administers, by id */
  public function administeredBy(User $user): array
  {
    return array_map('strval', $this->db->fetchAllKeyValue(
      'SELECT o.id, o.name FROM organization o WHERE o.id IN ('.self::ADMINISTERED.') ORDER BY o.name',
      ['user' => $user->getId()],
    ));
  }

  /** Drops entries older than RETENTION_DAYS; run nightly with the captures' retention. */
  public function purge(\DateTimeImmutable $now = new \DateTimeImmutable()): int
  {
    return (int) $this->db->executeStatement('DELETE FROM audit_log WHERE created_at < ?', [$now->modify('-'.self::RETENTION_DAYS.' days')->format('Y-m-d H:i:s')]);
  }

  private const string ADMINISTERED = "SELECT a.id FROM organization a WHERE a.owner_id = :user
    OR EXISTS (SELECT 1 FROM organization_member am WHERE am.organization_id = a.id AND am.user_id = :user AND am.role = 'admin')";

  private function via(): string
  {
    $request = $this->requests->getMainRequest();
    if ($request === null) {
      return 'system';
    }

    return match (true) {
      str_starts_with($request->getPathInfo(), '/api/') => 'api',
      str_starts_with($request->getPathInfo(), '/mcp') => 'mcp',
      default => 'admin',
    };
  }
}
