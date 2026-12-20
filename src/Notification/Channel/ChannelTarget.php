<?php

declare(strict_types=1);

namespace App\Notification\Channel;

use App\Repository\NotificationChannelRepository as Channels;

/**
 * Checks the address of a channel and masks it for display: a webhook URL often holds its token,
 * only its host and its last characters are shown once it is saved.
 */
final class ChannelTarget
{
  public const int MAX_LENGTH = 2000;

  /** @return string|null the translation key of the error, null when valid */
  public static function error(string $type, string $target): ?string
  {
    if ($target === '' || mb_strlen($target) > self::MAX_LENGTH) {
      return 'channel.target_required';
    }
    if ($type === Channels::TYPE_EMAIL) {
      return filter_var($target, FILTER_VALIDATE_EMAIL) === false ? 'error.invalid_email' : null;
    }

    $parts = parse_url($target);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (filter_var($target, FILTER_VALIDATE_URL) === false || $host === '' || isset($parts['user']) || !in_array($scheme, ['http', 'https'], true)) {
      return 'channel.url_invalid';
    }
    // The services' own webhooks are https only; a webhook of your own may be http, for a local receiver.
    if ($type !== Channels::TYPE_WEBHOOK && $scheme !== 'https') {
      return 'channel.url_https';
    }
    $path = (string) ($parts['path'] ?? '');

    return match ($type) {
      Channels::TYPE_SLACK => $host === 'hooks.slack.com' ? null : 'channel.url_slack',
      Channels::TYPE_DISCORD => in_array($host, ['discord.com', 'discordapp.com', 'ptb.discord.com', 'canary.discord.com'], true) && str_starts_with($path, '/api/webhooks/')
        ? null
        : 'channel.url_discord',
      default => null,
    };
  }

  public static function hint(string $type, string $target): string
  {
    if ($type === Channels::TYPE_EMAIL) {
      [$local, $domain] = array_pad(explode('@', $target, 2), 2, '');

      return mb_substr($local, 0, 1).'…@'.$domain;
    }
    $parts = parse_url($target);

    return mb_substr(sprintf('%s://%s/…%s', $parts['scheme'] ?? 'https', $parts['host'] ?? '', mb_substr($target, -4)), 0, 120);
  }
}
