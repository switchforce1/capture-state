<?php

declare(strict_types=1);

namespace App\Translation;

use Symfony\Contracts\Translation\TranslatableInterface;

/** A user-facing validation or business error, see TranslatableErrorTrait. */
final class UserMessageException extends \DomainException implements TranslatableInterface
{
  use TranslatableErrorTrait;
}
