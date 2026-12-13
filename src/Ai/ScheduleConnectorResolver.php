<?php

declare(strict_types=1);

namespace App\Ai;

use App\Entity\CaptureSchedule;
use App\Repository\AiConnectorRepository;
use App\Translation\UserMessageException;

/** The AI connector chosen on a schedule, opened with its owner's key. */
final class ScheduleConnectorResolver
{
  public function __construct(
    private readonly AiConnectorRepository $connectors,
    private readonly ConnectorVault $vault,
  ) {
  }

  /**
   * @return array{provider: AiProvider, model: string, key: string}
   *
   * @throws UserMessageException when the connector was deleted or disabled
   */
  public function resolve(CaptureSchedule $schedule): array
  {
    $owner = $schedule->getOwner();
    $id = $schedule->getAiConnectorId();
    $item = $owner === null || $id === null ? null : $this->connectors->activeKey($owner, $id);
    if ($item === null) {
      throw new UserMessageException('error.schedule_ai_connector_unavailable');
    }

    return [
      'provider' => AiProvider::from($item['provider']),
      'model' => $item['model'],
      'key' => $this->vault->open($item['sealed_key']),
    ];
  }
}
