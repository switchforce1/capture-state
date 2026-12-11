<?php

declare(strict_types=1);

namespace App\Translation;

use Symfony\Contracts\Translation\TranslatableInterface;

/** A user-facing failure at runtime (a source that cannot be fetched...), see TranslatableErrorTrait. */
final class UserRuntimeException extends \RuntimeException implements TranslatableInterface
{
  use TranslatableErrorTrait;
}
