<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Organization\CollectionAccess;
use App\Permission\Restrictable;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;

/**⁠​‌‌​​​‌‌​​‌‌​​‌‌​‌‌​​‌​​​‌‌‌​​​​​‌‌​​‌​​​‌​​​‌‌‌​‌​​‌‌‌​​‌‌​‌‌‌‌​‌​‌‌​‌​​‌‌​‌‌​‌​​‌‌‌​​‌​‌‌‌‌​​‌​‌​‌‌​​‌​​‌‌​​‌​​‌​‌​‌​‌​‌‌‌‌​​​⁠
 * Hides the buttons that change or run something from members who only read the collection
 * (OrganizationRoles::VIEWER). Only the display: CollectionAccess and ReadOnlyGuard refuse the
 * changes themselves, whatever path they take.
 */
trait EditorActions
{
  public static function getSubscribedServices(): array
  {
    return array_merge(parent::getSubscribedServices(), [CollectionAccess::class => '?'.CollectionAccess::class]);
  }

  /** The page of who sees and edits the element, for those who may change it. */
  private function permissionsAction(string $type): Action
  {
    return Action::new('permissions', 'permission.action')
      ->setIcon('fa fa-user-shield')
      ->displayIf(fn (Restrictable $element): bool => !$this->container->has(CollectionAccess::class) || $this->container->get(CollectionAccess::class)->canManagePermissions($element))
      ->linkToRoute('admin_permissions', static fn (Restrictable $element): array => ['type' => $type, 'id' => $element->getUuid()]);
  }

  /** Who sees and edits the element, on lists and detail pages. */
  private function permissionsField(): Field
  {
    return Field::new('visibility', 'permission.column')
      ->setSortable(false)
      ->setTemplatePath('admin/field/permissions.html.twig');
  }

  /** @param list<string> $names actions to hide besides edit and delete */
  private function forEditorsOnly(Actions $actions, array $names = []): Actions
  {
    $access = fn (): ?CollectionAccess => $this->container->has(CollectionAccess::class) ? $this->container->get(CollectionAccess::class) : null;
    $editable = static fn (?object $entity): bool => $entity === null || ($access()?->canEdit($entity) ?? true);
    // Capture, run, duplicate, delete: also for an application administrator, who changes nothing.
    $actionable = static fn (?object $entity): bool => $entity === null || ($access()?->canAct($entity) ?? true);
    foreach ([Crud::PAGE_INDEX, Crud::PAGE_DETAIL, Crud::PAGE_EDIT] as $page) {
      foreach ([Action::EDIT, Action::DELETE, ...$names] as $name) {
        // Only actions without a condition of their own: displayIf() would replace it.
        if ($actions->getAsDto($page)->getAction($page, $name) !== null) {
          $actions->update($page, $name, static fn (Action $action): Action => $action->displayIf($name === Action::EDIT ? $editable : $actionable));
        }
      }
    }

    return $actions;
  }
}
