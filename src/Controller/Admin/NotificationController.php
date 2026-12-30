<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\User;
use App\Identifier\MapUuid;
use App\Identifier\Uuids;
use App\Repository\NotificationRepository;
use App\Translation\TranslatesMessages;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The user's notifications: the bell of the header (templates/admin/layout/_notifications.html.twig)
 * and this page list them, newest first, until the user deletes them. Only the
 * user's own notifications are ever read or changed.
 */
#[AdminRoute('/notifications', name: 'notifications')]
final class NotificationController extends AbstractController
{
  use TranslatesMessages;

  public const int PAGE_SIZE = 25;

  public function __construct(private readonly NotificationRepository $notifications)
  {
  }

  #[AdminRoute('', name: 'index', options: ['methods' => ['GET']])]
  public function index(Request $request, #[CurrentUser] User $user): Response
  {
    $unreadOnly = $request->query->getString('filter') === 'unread';
    $total = $this->notifications->count($user->getId(), $unreadOnly);
    $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
    $page = min($pages, max(1, $request->query->getInt('page', 1)));

    return $this->render('admin/notification/index.html.twig', [
      'notifications' => $this->notifications->list($user->getId(), self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE, $unreadOnly),
      'unread' => $this->notifications->countUnread($user->getId()),
      'unread_only' => $unreadOnly,
      'page' => $page,
      'pages' => $pages,
      'total' => $total,
    ])->setPrivate()->setMaxAge(0);
  }

  /** Unread count, for the bell to refresh without reloading the page. */
  #[AdminRoute('/summary', name: 'summary', options: ['methods' => ['GET']])]
  public function summary(#[CurrentUser] User $user): JsonResponse
  {
    return (new JsonResponse(['unread' => $this->notifications->countUnread($user->getId())]))->setPrivate()->setMaxAge(0);
  }

  /** Opens what the notification is about, marking it read. */
  #[AdminRoute('/{id}/open', name: 'open', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
  public function open(Request $request, #[CurrentUser] User $user, #[MapUuid('notification')] int $id): Response
  {
    $this->checkToken($request, 'notification_'.$id);
    $notification = $this->notifications->find($user->getId(), $id) ?? throw $this->createNotFoundException();
    $this->notifications->markRead($user->getId(), $id);

    // The schedule may be gone, or no longer visible: the list then stays open.
    if ($notification['schedule_uuid'] === null) {
      return $this->redirectToRoute('admin_notifications_index', status: Response::HTTP_SEE_OTHER);
    }

    return $this->redirect(
      $this->generateUrl('admin_capture_schedule_detail', ['entityId' => $notification['schedule_uuid']])
        .($notification['run_uuid'] !== null ? '#run-'.$notification['run_uuid'] : '#schedule-runs'),
      Response::HTTP_SEE_OTHER,
    );
  }

  #[AdminRoute('/{id}/read', name: 'read', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
  public function read(Request $request, #[CurrentUser] User $user, #[MapUuid('notification')] int $id): Response
  {
    $this->checkToken($request, 'notification_'.$id);
    if (!$this->notifications->markRead($user->getId(), $id, $request->request->getString('read') !== '0')) {
      throw $this->createNotFoundException();
    }

    return $this->back($request);
  }

  #[AdminRoute('/{id}/delete', name: 'delete', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
  public function delete(Request $request, #[CurrentUser] User $user, #[MapUuid('notification')] int $id): Response
  {
    $this->checkToken($request, 'notification_'.$id);
    if (!$this->notifications->delete($user->getId(), $id)) {
      throw $this->createNotFoundException();
    }
    $this->flash('success', 'notification.deleted');

    return $this->back($request);
  }

  #[AdminRoute('/read-all', name: 'read_all', options: ['methods' => ['POST']])]
  public function readAll(Request $request, #[CurrentUser] User $user): Response
  {
    $this->checkToken($request, 'notifications');
    $this->notifications->markAllRead($user->getId());
    $this->flash('success', 'notification.all_read');

    return $this->back($request);
  }

  #[AdminRoute('/delete-read', name: 'delete_read', options: ['methods' => ['POST']])]
  public function deleteRead(Request $request, #[CurrentUser] User $user): Response
  {
    $this->checkToken($request, 'notifications');
    $count = $this->notifications->deleteRead($user->getId());
    $this->flash('success', 'notification.read_deleted', ['count' => $count]);

    return $this->redirectToRoute('admin_notifications_index', status: Response::HTTP_SEE_OTHER);
  }

  private function checkToken(Request $request, string $id): void
  {
    if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
      throw $this->createAccessDeniedException();
    }
  }

  /** Back to the list, on the same page and filter; never to another site. */
  private function back(Request $request): Response
  {
    $query = array_filter([
      'filter' => $request->request->getString('filter') === 'unread' ? 'unread' : null,
      'page' => max(1, $request->request->getInt('page', 1)) > 1 ? $request->request->getInt('page') : null,
    ]);

    return $this->redirectToRoute('admin_notifications_index', $query, Response::HTTP_SEE_OTHER);
  }
}
