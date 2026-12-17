<?php

declare(strict_types=1);

namespace App\Journey;

/** The AI answered something else than one of the actions of App\Journey\JourneyAgent. */
final class InvalidAgentAnswer extends \RuntimeException
{
}
