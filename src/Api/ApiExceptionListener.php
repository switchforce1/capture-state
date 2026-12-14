<?php

declare(strict_types=1);

namespace App\Api;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Errors of the API and the MCP endpoint answer in JSON, never with an HTML error page. */
final class ApiExceptionListener
{
  public function __construct(
    private readonly ApiErrorResponder $responder,
    private readonly LoggerInterface $logger,
  ) {
  }

  // After the security listener (priority 1), which turns a missing authentication into a 401.
  #[AsEventListener(event: KernelEvents::EXCEPTION, priority: -8)]
  public function onException(ExceptionEvent $event): void
  {
    if (!ApiPaths::matches($event->getRequest()->getPathInfo())) {
      return;
    }
    $error = $event->getThrowable();
    if (!$error instanceof ApiException && !$error instanceof HttpExceptionInterface) {
      $this->logger->error('API error: {message}', ['message' => $error->getMessage(), 'exception' => $error]);
    }
    $event->setResponse($this->responder->fromThrowable($error));
    $event->allowCustomResponseCode();
  }
}
