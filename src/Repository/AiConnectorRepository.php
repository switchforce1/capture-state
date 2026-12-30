<?php

namespace App\Repository;

use App\Ai\AiProvider;
use App\Entity\User;
use App\Translation\UserMessageException;
use Doctrine\DBAL\Connection;

final class AiConnectorRepository
{
  public function __construct(private readonly Connection $db)
  {
  }

  public function listFor(User $user, bool $activeOnly = false): array
  {
    return $this->db->fetchAllAssociativeIndexed(
      'SELECT id, uuid, name, provider, model, created_at, enabled::int AS enabled, preferred::int AS preferred
       FROM ai_connector WHERE user_id = ?'.($activeOnly ? ' AND enabled' : '').' ORDER BY name, id',
      [$user->getId()]
    );
  }

  public function activeKey(User $user, int $id): ?array
  {
    return $this->db->fetchAssociative(
      'SELECT provider, model, sealed_key FROM ai_connector WHERE user_id = ? AND id = ? AND enabled',
      [$user->getId(), $id]
    ) ?: null;
  }

  /** To test it: a disabled connector too. */
  public function savedKey(User $user, int $id): ?array
  {
    return $this->db->fetchAssociative(
      'SELECT provider, model, sealed_key FROM ai_connector WHERE user_id = ? AND id = ?',
      [$user->getId(), $id]
    ) ?: null;
  }

  public function save(User $user, int $id, string $name, AiProvider $provider, string $model, ?string $sealed, bool $enabled, bool $preferred): void
  {
    $this->db->transactional(function () use ($user, $id, $name, $provider, $model, $sealed, $enabled, $preferred) {
      $owner = $user->getId();
      $this->db->fetchOne('SELECT id FROM app_user WHERE id = ? FOR UPDATE', [$owner]);
      $values = ['name' => $name, 'provider' => $provider->value, 'model' => $model, 'enabled' => (int) $enabled];
      if ($sealed !== null) {
        $values['sealed_key'] = $sealed;
      }
      if ($id === 0) {
        if ($sealed === null) {
          throw new UserMessageException('error.connector_key_required');
        }
        $this->db->insert('ai_connector', $values + ['user_id' => $owner]);
        $id = (int) $this->db->fetchOne("SELECT currval(pg_get_serial_sequence('ai_connector', 'id'))");
      } else {
        $old = $this->db->fetchOne('SELECT provider FROM ai_connector WHERE user_id = ? AND id = ?', [$owner, $id]);
        if ($old === false) {
          throw new UserMessageException('error.connector_not_found');
        }
        if ($old !== $provider->value && $sealed === null) {
          throw new UserMessageException('error.connector_new_key_required');
        }
        if (!$enabled) {
          $values['preferred'] = 0;
        }
        $this->db->update('ai_connector', $values, ['user_id' => $owner, 'id' => $id]);
      }
      if ($preferred && $enabled) {
        $this->db->executeStatement('UPDATE ai_connector SET preferred = FALSE WHERE user_id = ? AND preferred', [$owner]);
        $this->db->update('ai_connector', ['preferred' => 1], ['user_id' => $owner, 'id' => $id]);
      } else {
        $this->db->executeStatement(
          'UPDATE ai_connector SET preferred = TRUE WHERE id = (
             SELECT id FROM ai_connector WHERE user_id = ? AND enabled ORDER BY id LIMIT 1
           ) AND NOT EXISTS (SELECT 1 FROM ai_connector WHERE user_id = ? AND preferred)', [$owner, $owner]
        );
      }
    });
  }
}
