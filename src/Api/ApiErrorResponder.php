<?php

declare(strict_types=1);

namespace App\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The JSON errors of the API: {"error": {"code", "message", "details"}}, the message in the request's language. */
final class ApiErrorResponder
{
  private const array HTTP_CODES = [
    400 => 'bad_request',
    401 => 'unauthorized',
    403 => 'forbidden',
    404 => 'not_found',
    405 => 'method_not_allowed',
    406 => 'not_acceptable',
    415 => 'unsupported_media_type',
    429 => 'rate_limited',
  ];

  public function __construct(private readonly TranslatorInterface $translator)
  {
  }

  public function fromThrowable(\Throwable $error): JsonResponse
  {
    if ($error instanceof \App\Organization\ReadOnlyException) {
      return $this->respond(403, 'read_only', $error->trans($this->translator));
    }
    if ($error instanceof ApiException) {
      return $this->respond($error->status, $error->errorCode, $error->trans($this->translator), $error->details);
    }
    $status = $error instanceof HttpExceptionInterface ? $error->getStatusCode() : 500;
    $code = self::HTTP_CODES[$status] ?? ($status >= 500 ? 'server_error' : 'error');
    // Only the status is told: an internal message may reveal details.
    $response = $this->respond($status, $code, $this->translator->trans('api.error.'.($status >= 500 ? 'server' : 'http'), ['status' => $status]));
    if ($error instanceof HttpExceptionInterface) {
      foreach (array_intersect_key($error->getHeaders(), ['Allow' => true, 'Retry-After' => true, 'WWW-Authenticate' => true]) as $name => $value) {
        $response->headers->set($name, $value);
      }
    }

    return $response;
  }

  public function unauthorized(): JsonResponse
  {
    $response = $this->respond(401, 'unauthorized', $this->translator->trans('api.error.unauthorized'));
    $response->headers->set('WWW-Authenticate', 'Bearer realm="Capture State"');

    return $response;
  }

  /** @param list<string> $details */
  public function respond(int $status, string $code, string $message, array $details = []): JsonResponse
  {
    $error = ['code' => $code, 'message' => $message];
    if ($details !== []) {
      $error['details'] = array_values($details);
    }
    $response = new JsonResponse(['error' => $error], $status);
    $response->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $response->headers->set('Cache-Control', 'no-store, private');

    return $response;
  }
}
