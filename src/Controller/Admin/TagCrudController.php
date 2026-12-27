<?php

namespace App\Controller\Admin;

use App\Entity\Tag;
use App\Entity\User;
use App\Tag\TagAccess;
use App\Translation\TranslatesMessages;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Constraints\NotBlank;

class TagCrudController extends AbstractCrudController
{
  use InlineFilters;
  use TranslatesMessages;

  /** The visibility chosen in the form, applied by TagAccess::share() before saving. */
  private ?string $sharing = null;

  public function __construct(private readonly TagAccess $access)
  {
  }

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
    $user = $this->currentUser();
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
    $user = $this->currentUser();
    $tag = $this->getContext()?->getEntity()->getInstance();
    $tag = $tag instanceof Tag ? $tag : $this->createEntity(Tag::class);
    $choices = $pageName === Crud::PAGE_NEW || $pageName === Crud::PAGE_EDIT ? $this->access->choices($tag, $user) : [];
    $sharing = $this->access->canShare($tag, $user);
    yield ChoiceField::new('sharing', 'tag.visibility')
      ->setTranslatableChoices($choices)
      ->setHelp($sharing ? ($user->isAdministrator() ? 'tag.help_administrator' : 'tag.help') : 'tag.help_creator')
      ->setRequired(true)
      ->setDisabled(!$sharing)
      ->setFormTypeOptions([
        // Nothing is chosen for them, unless there is no choice.
        'getter' => static fn (Tag $tag): ?string => $tag->getId() !== null || count($choices) === 1 ? ($tag->getId() !== null ? $tag->getSharing() : (string) array_key_first($choices)) : null,
        'setter' => function (Tag $tag, ?string $value): void {
          $this->sharing = $value;
        },
        'placeholder' => count($choices) > 1 && $tag->getId() === null ? 'tag.choose' : false,
        'constraints' => [new NotBlank()],
      ])
      ->onlyOnForms();
    yield Field::new('sharing', 'tag.visibility')
      ->formatValue(fn (mixed $value, ?Tag $tag): string => $tag === null ? '' : ($this->access->isSharedWith($tag, $user) ? $this->access->label($tag) : $this->trans('tag.elsewhere')))
      ->setSortable(false)
      ->hideOnForm();
    // An application administrator's address is not for everyone.
    yield AssociationField::new('owner', 'tag.created_by')
      ->formatValue(fn (mixed $value, ?Tag $tag): string => $tag?->getOrigin() === Tag::BY_ADMINISTRATOR ? $this->trans('tag.administrator') : (string) $tag?->getOwner()?->getUserIdentifier())
      ->setSortable(false)
      ->hideOnForm();
  }

  public function configureActions(Actions $actions): Actions
  {
    $canEdit = fn (Tag $tag): bool => $this->access->canEdit($tag, $this->currentUser());
    $canDelete = fn (Tag $tag): bool => $this->access->canDelete($tag, $this->currentUser());

    return parent::configureActions($actions)
      ->disable(Action::BATCH_DELETE)
      ->update(Crud::PAGE_INDEX, Action::EDIT, static fn (Action $action) => $action->displayIf($canEdit))
      ->update(Crud::PAGE_INDEX, Action::DELETE, static fn (Action $action) => $action->displayIf($canDelete))
      ->update(Crud::PAGE_DETAIL, Action::EDIT, static fn (Action $action) => $action->displayIf($canEdit))
      ->update(Crud::PAGE_DETAIL, Action::DELETE, static fn (Action $action) => $action->displayIf($canDelete));
  }

  public function edit(AdminContext $context): KeyValueStore|Response
  {
    // Before the form changes anything of it.
    $this->requireRight($this->access->canEdit($context->getEntity()->getInstance(), $this->currentUser()));

    return parent::edit($context);
  }

  public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
  {
    $this->access->share($entityInstance, $this->currentUser(), (string) $this->sharing);
    parent::persistEntity($entityManager, $entityInstance);
  }

  public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
  {
    $this->requireRight($this->access->canEdit($entityInstance, $this->currentUser()));
    if ($this->sharing !== null) {
      $this->access->share($entityInstance, $this->currentUser(), $this->sharing);
    }
    parent::updateEntity($entityManager, $entityInstance);
  }

  public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
  {
    $this->requireRight($this->access->canDelete($entityInstance, $this->currentUser()));
    parent::deleteEntity($entityManager, $entityInstance);
  }

  private function requireRight(bool $granted): void
  {
    if (!$granted) {
      throw $this->createAccessDeniedException();
    }
  }

  private function currentUser(): User
  {
    $user = $this->getUser();
    \assert($user instanceof User);

    return $user;
  }
}
