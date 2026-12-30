<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\SourceGroup;
use App\Entity\User;
use App\Identifier\Uuids;
use App\Permission\PermissionEditor;
use App\Permission\Permissions;
use App\Permission\Restrictable;
use App\Permission\Scope;
use App\Translation\TranslatesMessages;
use App\Translation\UserRuntimeException;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Who sees and who edits a collection, a source, a capture or a scenario, on one page, see App\Permission\Permissions. */
final class PermissionController extends AbstractController
{
  use TranslatesMessages;

  /** The CRUD routes of each type. */
  private const array ROUTES = ['collection' => 'admin_source_group', 'source' => 'admin_source', 'capture' => 'admin_snapshot', 'scenario' => 'admin_scenario'];

  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly Permissions $permissions,
    private readonly PermissionEditor $editor,
  ) {
  }

  #[AdminRoute('/permissions/{type}/{id}', name: 'permissions', options: ['methods' => ['GET', 'POST'], 'requirements' => ['type' => 'collection|source|capture|scenario', 'id' => Uuids::PATTERN]])]
  public function edit(string $type, string $id, Request $request, #[CurrentUser] User $user): Response
  {
    $element = $this->find($type, $id);
    if ($element === null || !$this->permissions->canManage($user, $element)) {
      throw $this->createNotFoundException();
    }
    $visibility = PermissionEditor::visibilityOf($element);
    $editing = PermissionEditor::editingOf($element);
    $error = null;
    if ($request->isMethod('POST')) {
      if (!$this->isCsrfTokenValid('permissions_'.$type.'_'.$id, $request->request->getString('_token'))) {
        throw $this->createAccessDeniedException();
      }
      $visibility = self::submitted($request, 'visibility');
      $editing = self::submitted($request, 'editing');
      try {
        $changed = $this->editor->change($user, $element, $visibility, $editing);
        $this->flash($changed ? 'success' : 'info', $changed ? 'permission.flash.saved' : 'permission.flash.unchanged', ['name' => (string) $element]);

        // Out of the user's sight now, for an administrator who chose another group: back to the list.
        return $this->find($type, $id) === null
          ? $this->redirectToRoute(self::ROUTES[$type].'_index', status: Response::HTTP_SEE_OTHER)
          : $this->redirectToRoute(self::ROUTES[$type].'_detail', ['entityId' => $id], Response::HTTP_SEE_OTHER);
      } catch (UserRuntimeException $exception) {
        $error = $this->errorMessage($exception);
      }
    }
    $parent = $element->getPermissionParent();

    return $this->render('admin/permission/edit.html.twig', [
      'type' => $type,
      'element' => $element,
      'back' => $this->generateUrl(self::ROUTES[$type].'_detail', ['entityId' => $id]),
      'owner' => Permissions::ownerOf($element),
      'parent' => $parent,
      'parent_visibility' => $parent === null ? null : Permissions::visibility($parent),
      'parent_editing' => $parent === null ? null : Permissions::editing($parent),
      'visibility_choices' => $this->editor->visibilityChoices($user, $element),
      'editing_choices' => $this->editor->editingChoices($user, $element),
      'visibility' => $visibility,
      'editing' => $editing,
      // A collection edited by everyone who sees it: the second list follows the first.
      'follows' => $element instanceof SourceGroup && $element->getEditing() === Scope::INHERIT,
      'error' => $error,
    ], new Response(status: $error === null ? 200 : 422));
  }

  /** @return list<string> */
  private static function submitted(Request $request, string $field): array
  {
    $values = $request->request->all()[$field] ?? [];

    return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
  }

  /** A query, unlike find(), always goes through the capture_access filter. */
  private function find(string $type, string $id): ?Restrictable
  {
    return $this->entityManager->getRepository(PermissionEditor::TYPES[$type])->findOneBy(['uuid' => $id]);
  }
}
