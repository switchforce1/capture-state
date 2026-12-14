<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/** Every request of a token to the API or the MCP endpoint counts against limiter.api_request. */
final class ApiRequestLimiter
{
  public function __construct(
    private readonly Security $security,
    private readonly ApiErrorResponder $responder,
    #[Autowire(service: 'limiter.api_request')]
    private readonly RateLimiterFactoryInterface $limiter,
  ) {
  }

  // After the firewall (priority 8).
  #[AsEventListener(event: KernelEvents::REQUEST, priority: 5)]
  public function onRequest(RequestEvent $event): void
  {
    if (!$event->isMainRequest() || !ApiPaths::matches($event->getRequest()->getPathInfo())) {
      return;
    }
    $user = $this->security->getUser();
    if (!$user instanceof User) {
      return;
    }
    $limit = $this->limiter->create('user-'.$user->getId())->consume();
    if (!$limit->isAccepted()) {
      $seconds = max(1, $limit->getRetryAfter()->getTimestamp() - time());
      $response = $this->responder->fromThrowable(new ApiException(429, 'rate_limited', 'api.error.rate_limited', ['seconds' => $seconds]));
      $response->headers->set('Retry-After', (string) $seconds);
      $event->setResponse($response);
    }
  }
}
