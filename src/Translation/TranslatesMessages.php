<?php

declare(strict_types=1);

namespace App\Translation;

use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Translation helpers for controllers: flash messages are translated when
 * they are added, in the language of the request that adds them.
 */
trait TranslatesMessages
{
  private TranslatorInterface $translator;

  #[Required]
  public function setTranslator(TranslatorInterface $translator): void
  {
    $this->translator = $translator;
  }

  /** @param array<string, mixed> $parameters */
  protected function trans(string $key, array $parameters = []): string
  {
    return $this->translator->trans($key, $parameters);
  }

  /** @param array<string, mixed> $parameters */
  protected function flash(string $type, string $key, array $parameters = []): void
  {
    $this->addFlash($type, $this->trans($key, $parameters));
  }

  /** The message of an error, translated when it carries a translation key. */
  protected function errorMessage(\Throwable $error): string
  {
    return $error instanceof TranslatableInterface ? $error->trans($this->translator) : $error->getMessage();
  }
}
