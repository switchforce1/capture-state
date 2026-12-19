<?php

declare(strict_types=1);

namespace App\Notification\Message;

/** Sends the daily or weekly digests of the e-mail channels, see App\Notification\Channel\DigestSender. */
final readonly class SendDigests
{
  public function __construct(public string $digest)
  {
  }
}
