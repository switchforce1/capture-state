<?php

declare(strict_types=1);

namespace App\Scheduler\Handler;

use App\Audit\AuditLog;
use App\Retention\CaptureRetention;
use App\Retention\PurgeResult;
use App\Scheduler\Message\PurgeExpiredCaptures;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class PurgeExpiredCapturesHandler
{
  public function __construct(
    private readonly CaptureRetention $retention,
    private readonly ClockInterface $clock,
    private readonly LoggerInterface $logger,
    private readonly ?AuditLog $audit = null,
  ) {
  }

  public function __invoke(PurgeExpiredCaptures $message): PurgeResult
  {
    $result = $this->retention->purge($this->clock->now());
    $this->logger->info('Captures past their retention deleted: {captures} captures, {groups} collection captures.', [
      'captures' => $result->captures,
      'groups' => $result->collectionCaptures,
    ]);
    // The audit log keeps a year, see AuditLog::RETENTION_DAYS.
    $this->audit?->purge($this->clock->now());

    return $result;
  }
}
