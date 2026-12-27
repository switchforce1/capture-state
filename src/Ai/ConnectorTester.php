<?php

declare(strict_types=1);

namespace App\Ai;

use App\Entity\User;
use App\Repository\AiConnectorRepository;
use App\Translation\UserMessageException;

/** Checks a saved connector, enabled or not, by asking its model for one word: the key, the model and the credit at once. */
final class ConnectorTester
{
  private const string PROMPT = 'Ceci est un test de connexion. Réponds uniquement par le mot OK.';

  public function __construct(
    private readonly AiConnectorRepository $connectors,
    private readonly ConnectorVault $vault,
    private readonly AiComparison $ai,
    private readonly AiUsage $usage,
  ) {
  }

  /**
   * @return float|null the seconds the provider took, null when the user has no such connector
   *
   * @throws UserMessageException why the provider refused, or that the saved key cannot be read
   */
  public function test(User $user, int $id): ?float
  {
    $connector = $this->connectors->savedKey($user, $id);
    if ($connector === null) {
      return null;
    }
    try {
      $key = $this->vault->open($connector['sealed_key']);
    } catch (\RuntimeException) {
      throw new UserMessageException('error.connector_unreadable');
    }
    $start = hrtime(true);
    $this->usage->within(
      (int) $user->getId(),
      $id,
      AiUsage::FEATURE_TEST,
      null,
      fn (): string => $this->ai->complete(AiProvider::from($connector['provider']), $connector['model'], $key, 'OK ?', self::PROMPT),
    );

    return (hrtime(true) - $start) / 1e9;
  }
}
