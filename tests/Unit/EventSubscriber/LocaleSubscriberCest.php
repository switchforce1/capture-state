<?php

declare(strict_types=1);

namespace Tests\Unit\EventSubscriber;

use App\EventSubscriber\LocaleSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Tests\Support\UnitTester;

final class LocaleSubscriberCest
{
  public function picksTheChosenThenRememberedThenBrowserLanguage(UnitTester $I): void
  {
    $I->assertSame('fr', $this->locale(Request::create('/', server: ['HTTP_ACCEPT_LANGUAGE' => ''])));
    $I->assertSame('es', $this->locale(Request::create('/', server: ['HTTP_ACCEPT_LANGUAGE' => 'es-ES,es;q=0.9'])));
    $I->assertSame('pt', $this->locale(Request::create('/', server: ['HTTP_ACCEPT_LANGUAGE' => 'pt-BR'])));
    $I->assertSame('fr', $this->locale(Request::create('/', server: ['HTTP_ACCEPT_LANGUAGE' => 'de-DE'])));
    $I->assertSame('en', $this->locale(Request::create('/', cookies: [LocaleSubscriber::COOKIE => 'en'], server: ['HTTP_ACCEPT_LANGUAGE' => 'es'])));
    $I->assertSame('fr', $this->locale(Request::create('/', cookies: [LocaleSubscriber::COOKIE => 'xx'], server: ['HTTP_ACCEPT_LANGUAGE' => ''])));
    $I->assertSame('pt', $this->locale(Request::create('/?_locale=pt', cookies: [LocaleSubscriber::COOKIE => 'en'])));
    $I->assertSame('fr', $this->locale(Request::create('/?_locale=xx', server: ['HTTP_ACCEPT_LANGUAGE' => ''])));
  }

  public function remembersOnlyAChosenLanguage(UnitTester $I): void
  {
    $I->assertSame('es', $this->rememberedLocale(Request::create('/?_locale=es')));
    $I->assertNull($this->rememberedLocale(Request::create('/', server: ['HTTP_ACCEPT_LANGUAGE' => 'es'])));
  }

  private function locale(Request $request): string
  {
    (new LocaleSubscriber())->onRequest($this->requestEvent($request));

    return $request->getLocale();
  }

  private function rememberedLocale(Request $request): ?string
  {
    $subscriber = new LocaleSubscriber();
    $subscriber->onRequest($this->requestEvent($request));
    $response = new Response();
    $subscriber->onResponse(new ResponseEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST, $response));
    foreach ($response->headers->getCookies() as $cookie) {
      if ($cookie->getName() === LocaleSubscriber::COOKIE) {
        return $cookie->getValue();
      }
    }

    return null;
  }

  private function requestEvent(Request $request): RequestEvent
  {
    return new RequestEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST);
  }

  private function kernel(): HttpKernelInterface
  {
    return new class implements HttpKernelInterface {
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
      {
        return new Response();
      }
    };
  }
}
