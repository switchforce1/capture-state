<?php

declare(strict_types=1);

namespace App\Security;

use App\Audit\AuditLog;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An administrator signed in as another user: the start and the end go to the audit log, the user's
 * own means of access stay theirs, and it ends at once for someone no longer an administrator.
 */
final class ImpersonationListener
{
  /** Pages, by route prefix, that only the user may post to: what they create would outlive the impersonation. */
  private const array OWN = ['admin_two_factor_', 'admin_api_tokens_'];

  public function __construct(
    private readonly Security $security,
    private readonly EntityManagerInterface $entityManager,
    private readonly AuditLog $audit,
    private readonly UrlGeneratorInterface $urls,
    private readonly TranslatorInterface $translator,
  ) {
  }

  #[AsEventListener]
  public function onSwitch(SwitchUserEvent $event): void
  {
    $token = $event->getToken();
    if ($token instanceof SwitchUserToken) {
      $this->record(AuditLog::IMPERSONATION_STARTED, $token);
    } elseif (($current = $this->security->getToken()) instanceof SwitchUserToken) {
      $this->record(AuditLog::IMPERSONATION_ENDED, $current);
    }
  }

  // After the firewall (8), before the page.
  #[AsEventListener(event: KernelEvents::REQUEST, priority: 5)]
  public function onRequest(RequestEvent $event): void
  {
    $token = $event->isMainRequest() ? $this->security->getToken() : null;
    if (!$token instanceof SwitchUserToken) {
      return;
    }
    // The session keeps the administrator as they were; the database tells what they are.
    $administrator = $token->getOriginalToken()->getUser();
    $administrator = $administrator instanceof User ? $this->entityManager->find(User::class, $administrator->getId()) : null;
    if ($administrator?->isAdministrator() !== true || !$administrator->isEnabled()) {
      $this->record(AuditLog::IMPERSONATION_ENDED, $token);
      $this->security->logout(false);
      $event->setResponse(new RedirectResponse($this->urls->generate('app_login'), Response::HTTP_SEE_OTHER));

      return;
    }

    $request = $event->getRequest();
    $route = $request->attributes->getString('_route');
    foreach (self::OWN as $prefix) {
      if (!$request->isMethodSafe() && str_starts_with($route, $prefix)) {
        $request->getSession()->getFlashBag()->add('danger', $this->translator->trans('impersonation.own_access'));
        $event->setResponse(new RedirectResponse($this->urls->generate($prefix.'index'), Response::HTTP_SEE_OTHER));

        return;
      }
    }
  }

  private function record(string $action, SwitchUserToken $token): void
  {
    $user = $token->getUser();
    $administrator = $token->getOriginalToken()->getUser();
    if ($user instanceof User && $administrator instanceof User) {
      $this->audit->record($action, 'user', $user->getId(), $user->getUserIdentifier(), actor: $administrator);
    }
  }
}
