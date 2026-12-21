<?php

declare(strict_types=1);

namespace App\Ai;

use App\Entity\CaptureSchedule;
use App\Repository\AiConnectorRepository;
use App\Translation\UserMessageException;

/**
 * The AI connector chosen on a schedule, or on one of its AI rules, opened
 * with its owner's key. Only the owner's enabled connectors can be opened: a
 * connector id from another account is unavailable. The key stays on the server.
 */
final class ScheduleConnectorResolver
{
  public function __construct(
    private readonly AiConnectorRepository $connectors,
    private readonly ConnectorVault $vault,
  ) {
  }

  /**
   * @return array{id: int, provider: AiProvider, model: string, key: string}
   *
   * @param int|null $connectorId a connector chosen on a rule, or null for the schedule's
   *
   * @throws UserMessageException when the connector was deleted or disabled
   */
  public function resolve(CaptureSchedule $schedule, ?int $connectorId = null): array
  {
    $owner = $schedule->getOwner();
    $id = $connectorId ?? $schedule->getAiConnectorId();
    $item = $owner === null || $id === null ? null : $this->connectors->activeKey($owner, $id);
    if ($item === null) {
      throw new UserMessageException('error.schedule_ai_connector_unavailable');
    }

    return [
      'id' => $id,
      'provider' => AiProvider::from($item['provider']),
      'model' => $item['model'],
      'key' => $this->vault->open($item['sealed_key']),
    ];
  }
}
