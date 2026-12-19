<?php

declare(strict_types=1);

namespace App\Notification\Message;

/** The report of a finished run, to one notification channel of the schedule's owner. */
final readonly class SendChannelAlert
{
  public function __construct(
    public int $channelId,
    public int $runId,
  ) {
  }
}
