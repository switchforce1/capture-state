<?php

declare(strict_types=1);

namespace App\Scheduler\Message;

/** Every night: deletes the captures past the retention of their collection, see App\Retention\CaptureRetention. */
final class PurgeExpiredCaptures
{
}
