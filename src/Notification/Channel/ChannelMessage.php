<?php

declare(strict_types=1);

namespace App\Notification\Channel;

/**
 * What a channel sends, already in the reader's language: a subject, a plain text, a link to the
 * page concerned, and for webhooks the event as data (documented in the README).
 */
final readonly class ChannelMessage
{
  /**
   * @param array<string, mixed> $event the webhook payload: event, id, created_at and its data
   */
  public function __construct(
    public string $subject,
    public string $text,
    public ?string $url,
    public array $event,
    public string $linkLabel = 'Capture State',
  ) {
  }
}
