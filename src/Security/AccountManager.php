<?php

declare(strict_types=1);

namespace App\Security;

use App\Audit\AuditLog;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Disables, enables and deletes accounts, for application administrators. Who may is checked by the
 * caller (AccountVoter); every change is in the audit log.
 */
final class AccountManager
{
  /** What others may use, and would lose with its owner. */
  private const string OWNED = 'SELECT EXISTS (SELECT 1 FROM source_group WHERE owner_id = :user)
    OR EXISTS (SELECT 1 FROM organization WHERE owner_id = :user)
    OR EXISTS (SELECT 1 FROM tag WHERE owner_id = :user)
    OR EXISTS (SELECT 1 FROM environment WHERE owner_id = :user AND (organization_id IS NOT NULL OR team_id IS NOT NULL))';

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly Connection $db,
    private readonly AuditLog $audit,
  ) {
  }

  public function setEnabled(User $user, bool $enabled): void
  {
    if ($user->isEnabled() === $enabled) {
      return;
    }
    $user->setEnabled($enabled);
    $this->entityManager->flush();
    $this->audit->record($enabled ? AuditLog::ACCOUNT_ENABLED : AuditLog::ACCOUNT_DISABLED, 'user', $user->getId(), $user->getUserIdentifier());
  }

  /**
   * Deletes the account with what is only its own (tokens, connectors, channels, notifications, private
   * environments); false, and nothing done, when it owns collections, organizations, tags or shared
   * environments.
   */
  public function delete(User $user): bool
  {
    $id = $user->getId();
    if ($this->db->fetchOne(self::OWNED, ['user' => $id])) {
      return false;
    }
    try {
      // By the database, which cascades, and so that a refusal leaves the entity manager open.
      $this->db->delete('app_user', ['id' => $id]);
    } catch (ForeignKeyConstraintViolationException) {
      // It got something in the meantime.
      return false;
    }
    $this->entityManager->detach($user);
    $this->audit->record(AuditLog::ACCOUNT_DELETED, 'user', $id, $user->getUserIdentifier());

    return true;
  }
}
