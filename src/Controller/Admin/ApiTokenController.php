<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLog;
use App\Entity\User;
use App\Identifier\MapUuid;
use App\Identifier\Uuids;
use App\Repository\ApiTokenRepository;
use App\Translation\TranslatesMessages;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The user's personal access tokens to the API and the MCP server. A new token
 * is shown once, right after its creation; only its hash is kept.
 */
#[AdminRoute('/api-tokens', name: 'api_tokens')]
final class ApiTokenController extends AbstractController
{
  use TranslatesMessages;

  private const string CREATED = 'api_token.created_value';

  public function __construct(
    private readonly ApiTokenRepository $tokens,
    private readonly ?AuditLog $audit = null,
  ) {
  }

  #[AdminRoute('', name: 'index', options: ['methods' => ['GET']])]
  public function index(Request $request, #[CurrentUser] User $user): Response
  {
    // Shown once: the session forgets it as soon as the page is rendered.
    $created = $request->getSession()->remove(self::CREATED);

    return $this->render('admin/api_token/index.html.twig', [
      'tokens' => $this->tokens->list($user->getId()),
      'created' => is_array($created) ? $created : null,
      'lifetimes' => ApiTokenRepository::LIFETIMES,
      'max' => ApiTokenRepository::MAX_PER_USER,
      'name' => $request->query->getString('name'),
    ])->setPrivate()->setMaxAge(0);
  }

  #[AdminRoute('/create', name: 'create', options: ['methods' => ['POST']])]
  public function create(Request $request, #[CurrentUser] User $user): Response
  {
    $this->checkToken($request);
    $name = trim($request->request->getString('name'));
    $days = $request->request->getInt('lifetime');
    if ($name === '' || mb_strlen($name) > 100) {
      $this->flash('danger', 'api_token.name_invalid');
    } elseif (!in_array($days, ApiTokenRepository::LIFETIMES, true)) {
      $this->flash('danger', 'api_token.lifetime_invalid');
    } elseif ($this->tokens->count($user->getId()) >= ApiTokenRepository::MAX_PER_USER) {
      $this->flash('danger', 'api_token.limit_reached', ['max' => ApiTokenRepository::MAX_PER_USER]);
    } else {
      $token = $this->tokens->create($user->getId(), $name, $days);
      $this->audit?->record(AuditLog::TOKEN_CREATED, 'api_token', $token['id'], $name, null, ['days' => $days]);
      $request->getSession()->set(self::CREATED, ['id' => $token['id'], 'name' => $name, 'token' => $token['token']]);
    }

    return $this->redirectToRoute('admin_api_tokens_index', status: Response::HTTP_SEE_OTHER);
  }

  #[AdminRoute('/{id}/revoke', name: 'revoke', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
  public function revoke(Request $request, #[CurrentUser] User $user, #[MapUuid('api_token')] int $id): Response
  {
    $this->checkToken($request);
    $name = array_values(array_filter($this->tokens->list($user->getId()), static fn (array $token): bool => (int) $token['id'] === $id))[0]['name'] ?? null;
    if (!$this->tokens->revoke($user->getId(), $id)) {
      throw $this->createNotFoundException();
    }
    $this->audit?->record(AuditLog::TOKEN_REVOKED, 'api_token', $id, $name);
    $this->flash('success', 'api_token.revoked');

    return $this->redirectToRoute('admin_api_tokens_index', status: Response::HTTP_SEE_OTHER);
  }

  private function checkToken(Request $request): void
  {
    if (!$this->isCsrfTokenValid('api_tokens', $request->request->getString('_token'))) {
      throw $this->createAccessDeniedException();
    }
  }
}
