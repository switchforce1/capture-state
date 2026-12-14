<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\ApiErrorResponder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/** A missing, unknown or expired token gets the same JSON 401, which tells nothing of the token. */
final class ApiAuthenticationResponder implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface
{
  public function __construct(private readonly ApiErrorResponder $responder)
  {
  }

  public function start(Request $request, ?AuthenticationException $authException = null): Response
  {
    return $this->responder->unauthorized();
  }

  public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
  {
    return $this->responder->unauthorized();
  }
}
