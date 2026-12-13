<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Event\AbstractLifecycleEvent;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterEntityDeletedEvent;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterEntityPersistedEvent;
use EasyCorp\Bundle\EasyAdminBundle\Event\AfterEntityUpdatedEvent;
use EasyCorp\Bundle\EasyAdminBundle\Provider\AdminContextProvider;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Confirms with a flash message that an admin form created, saved or deleted
 * a record, since EasyAdmin redirects without any. Only the matching form
 * actions count: the list's switches and batch deletions stay silent.
 */
final class CrudFeedbackSubscriber implements EventSubscriberInterface
{
  private const array MESSAGES = [
    AfterEntityPersistedEvent::class => [Action::NEW, 'flash.entity_created'],
    AfterEntityUpdatedEvent::class => [Action::EDIT, 'flash.entity_updated'],
    AfterEntityDeletedEvent::class => [Action::DELETE, 'flash.entity_deleted'],
  ];

  public function __construct(
    private readonly AdminContextProvider $adminContext,
    private readonly RequestStack $requestStack,
    private readonly TranslatorInterface $translator,
  ) {
  }

  public static function getSubscribedEvents(): array
  {
    return array_fill_keys(array_keys(self::MESSAGES), 'onEntitySaved');
  }

  public function onEntitySaved(AbstractLifecycleEvent $event): void
  {
    [$action, $key] = self::MESSAGES[$event::class];
    $crud = $this->adminContext->getContext()?->getCrud();
    $request = $this->requestStack->getMainRequest();
    $session = $request?->hasSession() ? $request->getSession() : null;
    // Switches in the list save through a PATCH request with the edit action.
    if ($crud?->getCurrentAction() !== $action || !$request->isMethod('POST') || !$session instanceof FlashBagAwareSessionInterface) {
      return;
    }

    $entity = $event->getEntityInstance();
    $label = $crud->getEntityLabelInSingular($entity);
    try {
      $name = $entity instanceof \Stringable ? trim((string) $entity) : '';
    } catch (\Throwable) {
      $name = ''; // A record whose label is not filled in.
    }
    $session->getFlashBag()->add('success', $this->translator->trans($key, [
      'entity' => $label instanceof TranslatableInterface ? $label->trans($this->translator) : $this->translator->trans((string) $label),
      'name' => $name,
      'named' => $name === '' ? 'no' : 'yes',
    ]));
  }
}
