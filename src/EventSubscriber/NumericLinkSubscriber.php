<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Identifier\UuidAdminUrlGenerator;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterCrudActionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The links kept from before the UUIDs (bookmarks, e-mails, chat messages), whose address ends with the id,
 * lead to the same page under its current address. After the action, so once EasyAdmin checked the access.
 */
final class NumericLinkSubscriber implements EventSubscriberInterface
{
  public function __construct(private readonly UuidAdminUrlGenerator $urls)
  {
  }

  public static function getSubscribedEvents(): array
  {
    return [AfterCrudActionEvent::class => 'redirect'];
  }

  public function redirect(AfterCrudActionEvent $event): void
  {
    $request = $event->getAdminContext()?->getRequest();
    if ($request === null || !$request->isMethodSafe() || !ctype_digit((string) $request->attributes->get(EA::ENTITY_ID))) {
      return;
    }
    // Same controller, action and query as the current request.
    $event->setResponse(new RedirectResponse($this->urls->generateUrl(), Response::HTTP_MOVED_PERMANENTLY));
  }
}
