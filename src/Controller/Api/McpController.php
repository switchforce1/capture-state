<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\User;
use App\Mcp\McpServer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The MCP endpoint (Streamable HTTP transport), authenticated by a personal
 * access token like the API. Each POST carries one JSON-RPC message and gets
 * a JSON answer: the server opens no event stream and keeps no session.
 */
final class McpController extends AbstractController
{
  public function __construct(private readonly McpServer $server)
  {
  }

  #[Route('/mcp', name: 'mcp', methods: ['POST'])]
  public function handle(Request $request, #[CurrentUser] User $user): Response
  {
    // Against DNS rebinding: a browser page of another site must not reach the server.
    $origin = $request->headers->get('Origin');
    if ($origin !== null && parse_url($origin, PHP_URL_HOST) !== $request->getHost()) {
      return new JsonResponse(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Origin not allowed.']], 403);
    }
    $version = $request->headers->get('MCP-Protocol-Version');
    if ($version !== null && !in_array($version, McpServer::PROTOCOL_VERSIONS, true)) {
      return new JsonResponse(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Unsupported protocol version.']], 400);
    }

    try {
      $message = json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
      return self::jsonRpc(McpServer::parseError(), 400);
    }
    if (is_array($message) && array_is_list($message) && $message !== []) {
      // Batches were removed from the protocol (2025-06-18).
      return self::jsonRpc(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Batches are not supported.']], 400);
    }

    $answer = $this->server->handle($message, $user);

    return $answer === null ? new Response(null, Response::HTTP_ACCEPTED) : self::jsonRpc($answer);
  }

  /** No event stream is offered, and there is no session to end. */
  #[Route('/mcp', name: 'mcp_other', methods: ['GET', 'DELETE'])]
  public function other(): Response
  {
    return new Response(null, Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
  }

  /** @param array<string, mixed> $data */
  private static function jsonRpc(array $data, int $status = 200): JsonResponse
  {
    $response = new JsonResponse($data, $status);
    $response->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $response->headers->set('Cache-Control', 'no-store, private');

    return $response;
  }
}
