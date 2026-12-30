<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Api\ApiActions;
use App\Api\ApiException;
use App\Api\ApiReader;
use App\Api\ApiWriter;
use App\Entity\User;
use App\Identifier\Uuids;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The JSON API, authenticated by a personal access token (Authorization: Bearer).
 * It reads what the admin shows the user and runs the same actions; see
 * App\Api\ApiReader and App\Api\ApiActions, shared with the MCP server.
 */
#[Route('/api/v1', name: 'api_', format: 'json')]
final class ApiController extends AbstractController
{
  /** The UUID the API returns, or the id it returned before. */
  private const array ID = ['id' => Uuids::PATTERN.'|\d+'];

  public function __construct(
    private readonly ApiReader $reader,
    private readonly ApiActions $actions,
    private readonly ApiWriter $writer,
  ) {
  }

  #[Route('/me', name: 'me', methods: ['GET'])]
  public function me(#[CurrentUser] User $user): JsonResponse
  {
    return self::json200($this->reader->me($user));
  }

  #[Route('/collections', name: 'collections', methods: ['GET'])]
  public function collections(Request $request): JsonResponse
  {
    return self::json200($this->reader->collections($request->query->all()));
  }

  /** Creates a collection owned by the user; see ApiWriter for the fields. */
  #[Route('/collections', name: 'collection_create', methods: ['POST'])]
  public function createCollection(Request $request, #[CurrentUser] User $user): JsonResponse
  {
    return self::json200(['data' => $this->writer->createCollection($user, self::body($request))], 201);
  }

  /** Changes the fields given, null clearing an optional one. */
  #[Route('/collections/{id}', name: 'collection_update', requirements: self::ID, methods: ['PATCH'])]
  public function updateCollection(Request $request, #[CurrentUser] User $user, string $id): JsonResponse
  {
    return self::json200(['data' => $this->writer->updateCollection($user, $id, self::body($request))]);
  }

  /** Creates a source in a collection the user sees; its request is accepted, never returned. */
  #[Route('/sources', name: 'source_create', methods: ['POST'])]
  public function createSource(Request $request, #[CurrentUser] User $user): JsonResponse
  {
    return self::json200(['data' => $this->writer->createSource($user, self::body($request))], 201);
  }

  #[Route('/sources/{id}', name: 'source_update', requirements: self::ID, methods: ['PATCH'])]
  public function updateSource(Request $request, #[CurrentUser] User $user, string $id): JsonResponse
  {
    return self::json200(['data' => $this->writer->updateSource($user, $id, self::body($request))]);
  }

  /** Creates a schedule owned by the user, validated like the admin's wizard. */
  #[Route('/schedules', name: 'schedule_create', methods: ['POST'])]
  public function createSchedule(Request $request, #[CurrentUser] User $user): JsonResponse
  {
    return self::json200(['data' => $this->writer->createSchedule($user, self::body($request))], 201);
  }

  #[Route('/schedules/{id}', name: 'schedule_update', requirements: self::ID, methods: ['PATCH'])]
  public function updateSchedule(Request $request, #[CurrentUser] User $user, string $id): JsonResponse
  {
    return self::json200(['data' => $this->writer->updateSchedule($user, $id, self::body($request))]);
  }

  #[Route('/collections/{id}', name: 'collection', requirements: self::ID, methods: ['GET'])]
  public function collection(string $id): JsonResponse
  {
    return self::json200(['data' => $this->reader->collection($id)]);
  }

  #[Route('/collections/{id}/capture', name: 'collection_capture_create', requirements: self::ID, methods: ['POST'])]
  public function captureCollection(Request $request, #[CurrentUser] User $user, string $id): JsonResponse
  {
    $body = self::body($request);

    return self::json200(['data' => $this->actions->captureCollection($user, $id, $body['name'] ?? null, $body['environment'] ?? null)], 201);
  }

  #[Route('/collections/{id}/compare-environments', name: 'collection_compare_environments', requirements: self::ID, methods: ['POST'])]
  public function compareEnvironments(Request $request, #[CurrentUser] User $user, string $id): JsonResponse
  {
    $body = self::body($request);

    return self::json200(['data' => $this->actions->compareEnvironments($user, $id, $body['first'] ?? null, $body['second'] ?? null, $body['reason'] ?? null)], 201);
  }

  #[Route('/environments', name: 'environments', methods: ['GET'])]
  public function environments(Request $request, #[CurrentUser] User $user): JsonResponse
  {
    return self::json200($this->reader->environments($user, $request->query->all()));
  }

  #[Route('/sources', name: 'sources', methods: ['GET'])]
  public function sources(Request $request): JsonResponse
  {
    return self::json200($this->reader->sources($request->query->all()));
  }

  #[Route('/sources/{id}', name: 'source', requirements: self::ID, methods: ['GET'])]
  public function source(string $id): JsonResponse
  {
    return self::json200(['data' => $this->reader->source($id)]);
  }

  #[Route('/sources/{id}/capture', name: 'source_capture', requirements: self::ID, methods: ['POST'])]
  public function captureSource(Request $request, #[CurrentUser] User $user, string $id): JsonResponse
  {
    return self::json200(['data' => $this->actions->captureSource($user, $id, self::body($request)['environment'] ?? null)], 201);
  }

  #[Route('/captures', name: 'captures', methods: ['GET'])]
  public function captures(Request $request): JsonResponse
  {
    return self::json200($this->reader->captures($request->query->all()));
  }

  /** With the exact response; ?max_length= and ?offset= return a part of a large content. */
  #[Route('/captures/{id}', name: 'capture', requirements: self::ID, methods: ['GET'])]
  public function capture(Request $request, string $id): JsonResponse
  {
    [$maxLength, $offset] = self::slice($request);

    return self::json200(['data' => $this->reader->capture($id, $maxLength, $offset)]);
  }

  #[Route('/collection-captures', name: 'collection_captures', methods: ['GET'])]
  public function collectionCaptures(Request $request): JsonResponse
  {
    return self::json200($this->reader->collectionCaptures($request->query->all()));
  }

  #[Route('/collection-captures/{id}', name: 'collection_capture', requirements: self::ID, methods: ['GET'])]
  public function collectionCapture(string $id): JsonResponse
  {
    return self::json200(['data' => $this->reader->collectionCapture($id)]);
  }

  #[Route('/comparisons', name: 'comparisons', methods: ['GET'])]
  public function comparisons(Request $request): JsonResponse
  {
    return self::json200($this->reader->comparisons($request->query->all()));
  }

  /** Body: {"capture1_id": "<uuid>", "capture2_id": "<uuid>", "reason": "…"}; capture 1 is the reference. */
  #[Route('/comparisons', name: 'comparison_create', methods: ['POST'])]
  public function compareCaptures(Request $request, #[CurrentUser] User $user): JsonResponse
  {
    $body = self::body($request);

    return self::json200(['data' => $this->actions->compareCaptures($user, $body['capture1_id'] ?? null, $body['capture2_id'] ?? null, $body['reason'] ?? null)], 201);
  }

  /** With the differences; ?max_length= and ?offset= return them as a part of their JSON text. */
  #[Route('/comparisons/{id}', name: 'comparison', requirements: self::ID, methods: ['GET'])]
  public function comparison(Request $request, string $id): JsonResponse
  {
    [$maxLength, $offset] = self::slice($request);

    return self::json200(['data' => $this->reader->comparison($id, $maxLength, $offset)]);
  }

  #[Route('/collection-comparisons', name: 'collection_comparisons', methods: ['GET'])]
  public function collectionComparisons(Request $request): JsonResponse
  {
    return self::json200($this->reader->collectionComparisons($request->query->all()));
  }

  /** Body: {"collection_capture1_id": "<uuid>", "collection_capture2_id": "<uuid>", "reason": "…"}. */
  #[Route('/collection-comparisons', name: 'collection_comparison_create', methods: ['POST'])]
  public function compareCollectionCaptures(Request $request, #[CurrentUser] User $user): JsonResponse
  {
    $body = self::body($request);

    return self::json200(['data' => $this->actions->compareCollectionCaptures(
      $user,
      $body['collection_capture1_id'] ?? null,
      $body['collection_capture2_id'] ?? null,
      $body['reason'] ?? null,
    )], 201);
  }

  #[Route('/collection-comparisons/{id}', name: 'collection_comparison', requirements: self::ID, methods: ['GET'])]
  public function collectionComparison(string $id): JsonResponse
  {
    return self::json200(['data' => $this->reader->collectionComparison($id)]);
  }

  #[Route('/schedules', name: 'schedules', methods: ['GET'])]
  public function schedules(Request $request): JsonResponse
  {
    return self::json200($this->reader->schedules($request->query->all()));
  }

  #[Route('/schedules/{id}', name: 'schedule', requirements: self::ID, methods: ['GET'])]
  public function schedule(string $id): JsonResponse
  {
    return self::json200(['data' => $this->reader->schedule($id)]);
  }

  /** A run of a schedule, to follow until `done`: what a pipeline polls, see ci/github-action. */
  #[Route('/runs/{id}', name: 'run', requirements: self::ID, methods: ['GET'])]
  public function run(string $id): JsonResponse
  {
    return self::json200(['data' => $this->reader->run($id)]);
  }

  /** Queues a run, like Run now; the worker runs it and its report arrives as a notification. */
  #[Route('/schedules/{id}/run', name: 'schedule_run', requirements: self::ID, methods: ['POST'])]
  public function runSchedule(#[CurrentUser] User $user, string $id): JsonResponse
  {
    return self::json200(['data' => $this->actions->runSchedule($user, $id)], 202);
  }

  #[Route('/notifications', name: 'notifications', methods: ['GET'])]
  public function notifications(Request $request, #[CurrentUser] User $user): JsonResponse
  {
    return self::json200($this->reader->notifications($user, $request->query->all()));
  }

  /** Body: {"read": false} marks it unread again. */
  #[Route('/notifications/{id}/read', name: 'notification_read', requirements: self::ID, methods: ['POST'])]
  public function markNotification(Request $request, #[CurrentUser] User $user, string $id): JsonResponse
  {
    return self::json200(['data' => $this->actions->markNotification($user, $id, self::body($request)['read'] ?? true)]);
  }

  #[Route('/notifications/read-all', name: 'notifications_read_all', methods: ['POST'])]
  public function markAllNotificationsRead(#[CurrentUser] User $user): JsonResponse
  {
    return self::json200(['data' => $this->actions->markAllNotificationsRead($user)]);
  }

  /** @param array<string, mixed> $data */
  private static function json200(array $data, int $status = 200): JsonResponse
  {
    $response = new JsonResponse($data, $status);
    $response->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $response->headers->set('Cache-Control', 'no-store, private');

    return $response;
  }

  /** @return array<string, mixed> */
  private static function body(Request $request): array
  {
    if (trim($request->getContent()) === '') {
      return [];
    }
    try {
      return $request->toArray();
    } catch (\Throwable) {
      throw new ApiException(400, 'invalid_json', 'api.error.invalid_json');
    }
  }

  /** @return array{int|null, int} */
  private static function slice(Request $request): array
  {
    $maxLength = ApiReader::optionalPositive($request->query->all(), 'max_length');
    $offset = $request->query->getString('offset');
    if ($offset !== '' && preg_match('/^\d{1,12}$/', $offset) !== 1) {
      throw ApiException::invalid('offset');
    }

    return [$maxLength, (int) $offset];
  }
}
