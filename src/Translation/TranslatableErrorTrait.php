<?php

declare(strict_types=1);

namespace App\Translation;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * For errors shown to the user: the exception message is a translation key,
 * rendered in the reader's language by whoever displays it.
 */
trait TranslatableErrorTrait
{
  /** @var array<string, mixed> */
  private array $parameters = [];

  /** @param array<string, mixed> $parameters */
  public function __construct(string $key, array $parameters = [], ?\Throwable $previous = null)
  {
    parent::__construct($key, 0, $previous);
    $this->parameters = $parameters;
  }

  /** @return array<string, mixed> */
  public function getParameters(): array
  {
    return $this->parameters;
  }

  public function trans(TranslatorInterface $translator, ?string $locale = null): string
  {
    return $translator->trans($this->getMessage(), $this->parameters, null, $locale);
  }
}
