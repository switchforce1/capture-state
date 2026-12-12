<?php

namespace App\Controller\Admin;

use App\Entity\Tag;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

class TagCrudController extends AbstractCrudController
{
  use InlineFilters;

  public static function getEntityFqcn(): string
  {
    return Tag::class;
  }

  public function configureCrud(Crud $crud): Crud
  {
    return $crud
      ->setEntityLabelInSingular('entity.tag.singular')
      ->setEntityLabelInPlural('entity.tag.plural');
  }

  public function createEntity(string $entityFqcn): Tag
  {
    /** @var User $user */
    $user = $this->getUser();
    $tag = new Tag();
    $tag->setOwner($user);

    return $tag;
  }

  public function configureFilters(Filters $filters): Filters
  {
    return $filters
      ->add(TextFilter::new('label', 'field.label'))
      ->add(TextFilter::new('description', 'field.description'));
  }

  public function configureFields(string $pageName): iterable
  {
    yield TextField::new('label', 'field.label');
    yield TextareaField::new('description', 'field.description');
  }

  public function configureActions(Actions $actions): Actions
  {
    $ownsTag = fn (Tag $tag): bool => $tag->getOwner() === $this->getUser();

    return parent::configureActions($actions)
      ->disable(Action::BATCH_DELETE)
      ->update(Crud::PAGE_INDEX, Action::EDIT, static fn (Action $action) => $action->displayIf($ownsTag))
      ->update(Crud::PAGE_INDEX, Action::DELETE, static fn (Action $action) => $action->displayIf($ownsTag))
      ->update(Crud::PAGE_DETAIL, Action::EDIT, static fn (Action $action) => $action->displayIf($ownsTag))
      ->update(Crud::PAGE_DETAIL, Action::DELETE, static fn (Action $action) => $action->displayIf($ownsTag));
  }

  public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
  {
    $this->requireOwner($entityInstance);
    parent::updateEntity($entityManager, $entityInstance);
  }

  public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
  {
    $this->requireOwner($entityInstance);
    parent::deleteEntity($entityManager, $entityInstance);
  }

  private function requireOwner(Tag $tag): void
  {
    if ($tag->getOwner() !== $this->getUser()) {
      throw $this->createAccessDeniedException();
    }
  }
}
