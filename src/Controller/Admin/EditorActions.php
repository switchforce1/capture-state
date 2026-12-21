<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Organization\CollectionAccess;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;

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

  /** @param list<string> $names actions to hide besides edit and delete */
  private function forEditorsOnly(Actions $actions, array $names = []): Actions
  {
    $editable = fn (?object $entity): bool => $entity === null || ($this->container->has(CollectionAccess::class) ? $this->container->get(CollectionAccess::class)->canEdit($entity) : true);
    foreach ([Crud::PAGE_INDEX, Crud::PAGE_DETAIL, Crud::PAGE_EDIT] as $page) {
      foreach ([Action::EDIT, Action::DELETE, ...$names] as $name) {
        // Only actions without a condition of their own: displayIf() would replace it.
        if ($actions->getAsDto($page)->getAction($page, $name) !== null) {
          $actions->update($page, $name, static fn (Action $action): Action => $action->displayIf($editable));
        }
      }
    }

    return $actions;
  }
}
