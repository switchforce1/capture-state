<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Types\Types;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class CaptureAccessListener
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly Security $security,
  ) {
  }

  // The firewall authenticates at priority 8 and EasyAdmin loads entities at priority 1.
  #[AsEventListener(event: KernelEvents::REQUEST, priority: 4)]
  public function scopeCaptures(RequestEvent $event): void
  {
    if (!$event->isMainRequest()) {
      return;
    }

    $user = $this->security->getUser();
    $this->entityManager->getFilters()->enable('capture_access')
      ->setParameter('user_id', $user instanceof User ? $user->getId() : 0, Types::INTEGER);
  }

  #[AsEventListener(event: KernelEvents::FINISH_REQUEST)]
  public function clearScope(FinishRequestEvent $event): void
  {
    if ($event->isMainRequest() && $this->entityManager->getFilters()->isEnabled('capture_access')) {
      $this->entityManager->getFilters()->disable('capture_access');
    }
  }
}
