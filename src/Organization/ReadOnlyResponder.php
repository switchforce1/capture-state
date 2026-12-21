<?php

declare(strict_types=1);

namespace App\Organization;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** In the admin, a refused change goes back to the previous page with its reason, rather than a 403 page.⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠ */
final class ReadOnlyResponder
{
  public function __construct(
    private readonly UrlGeneratorInterface $urls,
    private readonly TranslatorInterface $translator,
  ) {
  }

  #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
  public function onException(ExceptionEvent $event): void
  {
    $error = $event->getThrowable();
    while (!$error instanceof ReadOnlyException && $error->getPrevious() !== null) {
      $error = $error->getPrevious();
    }
    $request = $event->getRequest();
    if (!$error instanceof ReadOnlyException || preg_match('#^/(api|mcp)(/|$)#', $request->getPathInfo()) === 1) {
      return;
    }
    $session = $request->hasSession() ? $request->getSession() : null;
    if ($session instanceof FlashBagAwareSessionInterface) {
      $session->getFlashBag()->add('danger', $error->trans($this->translator));
    }
    $referer = (string) $request->headers->get('referer');
    $back = $referer !== '' && parse_url($referer, PHP_URL_HOST) === $request->getHost() && $referer !== $request->getUri()
      ? $referer
      : $this->urls->generate('admin');
    $event->setResponse(new RedirectResponse($back));
  }
}
