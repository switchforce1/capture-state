<?php

declare(strict_types=1);

namespace App\Notification\Handler;

use App\Notification\Channel\DigestSender;
use App\Notification\Message\SendDigests;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class SendDigestsHandler
{
  public function __construct(private readonly DigestSender $digests)
  {
  }

  /** @return int the digests sent */
  public function __invoke(SendDigests $message): int
  {
    return $this->digests->sendAll($message->digest);
  }
}
