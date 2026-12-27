<?php

declare(strict_types=1);

namespace App\Ai;

use App\Entity\CaptureSchedule;
use App\Repository\AiUsageRepository;
use App\Translation\UserMessageException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Who an AI call is for: the code that calls the AI wraps it in within(), with the user, the connector,
 * the feature and the schedule that runs it, and AiComparison::complete(), through which every call goes,
 * checks the schedule's ceiling before sending and records the tokens the provider counted after.
 *
 * A schedule's ceiling (CaptureSchedule::getAiTokenLimit(), tokens per calendar month) suspends its AI
 * calls once reached: each one is refused with ai_usage.error.schedule_limit, which the check, analysis
 * or journey reports as it reports any AI failure, until the next month or a higher ceiling.
 */
final class AiUsage implements ResetInterface
{
  public const FEATURE_ANALYSIS = 'analysis';
  public const FEATURE_CHAT = 'chat';
  public const FEATURE_CHECK = 'check';
  public const FEATURE_SUGGESTION = 'suggestion';
  public const FEATURE_PLANNING = 'planning';
  public const FEATURE_JOURNEY = 'journey';
  public const FEATURE_DIGEST = 'digest';
  public const FEATURE_TEST = 'test';
  public const FEATURES = [
    self::FEATURE_ANALYSIS, self::FEATURE_CHAT, self::FEATURE_CHECK, self::FEATURE_SUGGESTION,
    self::FEATURE_PLANNING, self::FEATURE_JOURNEY, self::FEATURE_DIGEST, self::FEATURE_TEST,
  ];

  /** @var list<array{user: int, connector: ?int, feature: string, schedule: ?int, limit: ?int}> the calls being made, innermost last */
  private array $scopes = [];

  public function __construct(
    private readonly AiUsageRepository $usage,
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * Runs the AI calls of $call on behalf of this user, connector, feature and schedule.
   *
   * @template T
   *
   * @param callable(): T $call
   *
   * @return T
   */
  public function within(int $userId, ?int $connectorId, string $feature, ?CaptureSchedule $schedule, callable $call): mixed
  {
    $this->scopes[] = [
      'user' => $userId,
      'connector' => $connectorId,
      'feature' => $feature,
      'schedule' => $schedule?->getId(),
      'limit' => $schedule?->getAiTokenLimit(),
    ];
    try {
      return $call();
    } finally {
      array_pop($this->scopes);
    }
  }

  /**
   * Before a call: refused once the schedule that makes it reached its ceiling this month.
   *
   * @throws UserMessageException
   */
  public function guard(): void
  {
    $scope = array_last($this->scopes);
    if ($scope === null || $scope['schedule'] === null || $scope['limit'] === null) {
      return;
    }
    $used = $this->usage->scheduleTokensThisMonth($scope['schedule']);
    if ($used >= $scope['limit']) {
      throw new UserMessageException('ai_usage.error.schedule_limit', ['used' => $used, 'limit' => $scope['limit']]);
    }
  }

  /** After a call: the tokens the provider counted, for whoever the call was made. Never fails the call. */
  public function record(AiProvider $provider, string $model, int $input, int $output): void
  {
    $scope = array_last($this->scopes);
    if ($scope === null) {
      $this->logger->warning('AI call outside AiUsage::within(): its tokens are not recorded.', ['provider' => $provider->value, 'model' => $model]);

      return;
    }
    try {
      $this->usage->record($scope['user'], $scope['connector'], $provider->value, $model, $scope['feature'], $scope['schedule'], $input, $output);
    } catch (\Throwable $exception) {
      $this->logger->error('AI usage not recorded: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);
    }
  }

  /** A worker handles one message after another: nothing carries over. */
  public function reset(): void
  {
    $this->scopes = [];
  }
}
