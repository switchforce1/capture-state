<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Dto\PaginatorDto;
use EasyCorp\Bundle\EasyAdminBundle\Event\BeforeCrudActionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Applies the number of rows per page chosen under the lists (?pageSize=).
 * Only the offered sizes are accepted, so a URL cannot ask for a huge page.
 */
final class PageSizeSubscriber implements EventSubscriberInterface
{
  public const string PARAMETER = 'pageSize';
  public const array SIZES = [10, 20, 50, 100];

  public static function getSubscribedEvents(): array
  {
    return [BeforeCrudActionEvent::class => 'onCrudAction'];
  }

  public function onCrudAction(BeforeCrudActionEvent $event): void
  {
    $context = $event->getAdminContext();
    $crud = $context?->getCrud();
    if ($crud === null || $crud->getCurrentAction() !== Action::INDEX) {
      return;
    }

    $size = (int) ($context->getRequest()->query->all()[self::PARAMETER] ?? 0);
    if (!in_array($size, self::SIZES, true)) {
      return;
    }

    $paginator = $crud->getPaginator();
    $crud->setPaginator(new PaginatorDto(
      $size,
      $paginator->getRangeSize(),
      $paginator->getRangeEdgeSize(),
      $paginator->fetchJoinCollection(),
      $paginator->useOutputWalkers(),
    ));
  }
}
