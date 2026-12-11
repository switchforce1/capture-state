<?php

declare(strict_types=1);

namespace App\Formatter;

/**
 * Captured content that cannot be parsed for its source type. It extends
 * \JsonException so the comparison actions keep handling every type alike.
 */
final class UnreadableContentException extends \JsonException
{
}
