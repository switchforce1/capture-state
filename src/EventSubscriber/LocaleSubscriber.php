<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Translation\Locales;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Picks the interface language: a ?_locale= choice (the language switchers,
 * EasyAdmin's included) is remembered in a cookie; otherwise the cookie, then
 * the browser's Accept-Language, then French.
 */
final class LocaleSubscriber implements EventSubscriberInterface
{
  public const string COOKIE = 'capture_state_locale';
  private const string CHOSEN = '_cs_chosen_locale';

  public static function getSubscribedEvents(): array
  {
    return [
      // Before Symfony's LocaleListener (16) so the translator gets this locale.
      KernelEvents::REQUEST => ['onRequest', 20],
      KernelEvents::RESPONSE => 'onResponse',
    ];
  }

  public function onRequest(RequestEvent $event): void
  {
    $request = $event->getRequest();
    $chosen = $request->query->getString('_locale');
    if (Locales::isSupported($chosen)) {
      $request->attributes->set(self::CHOSEN, $chosen);
      $request->setLocale($chosen);

      return;
    }

    $remembered = $request->cookies->getString(self::COOKIE);
    $request->setLocale(Locales::isSupported($remembered)
      ? $remembered
      : ($request->getPreferredLanguage(Locales::codes()) ?? Locales::DEFAULT));
  }

  public function onResponse(ResponseEvent $event): void
  {
    $chosen = $event->getRequest()->attributes->get(self::CHOSEN);
    if (!$event->isMainRequest() || !is_string($chosen)) {
      return;
    }

    $event->getResponse()->headers->setCookie(Cookie::create(self::COOKIE, $chosen)
      ->withExpires(new \DateTimeImmutable('+1 year'))
      ->withSameSite(Cookie::SAMESITE_LAX)
      ->withSecure($event->getRequest()->isSecure()));
  }
}
