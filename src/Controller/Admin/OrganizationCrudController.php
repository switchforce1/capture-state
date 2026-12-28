<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLog;
use App\Builder\OrganizationOverviewBuilder;
use App\Entity\Organization;
use App\Entity\User;
use App\Filter\OrganizationRoleFilter;
use App\Http\NetworkExceptions;
use App\Repository\OrganizationRepository;
use App\Translation\TranslatesMessages;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

final class OrganizationCrudController extends AbstractCrudController
{
  use InlineFilters;
  use TranslatesMessages;

  public function __construct(
    private readonly OrganizationOverviewBuilder $overviewBuilder,
    private readonly OrganizationRepository $organizations,
    private readonly NetworkExceptions $networkExceptions,
    private readonly AuditLog $audit,
  ) {
  }

  public static function getEntityFqcn(): string
  {
    return Organization::class;
  }

  public function configureCrud(Crud $crud): Crud
  {
    return $crud
      ->setEntityLabelInSingular('entity.organization.singular')
      ->setEntityLabelInPlural('entity.organization.plural')
      ->setPageTitle(Crud::PAGE_DETAIL, static fn (Organization $organization): string => $organization->getName())
      ->setPageTitle(Crud::PAGE_EDIT, fn (Organization $organization): string => $this->trans('page.organization_edit', ['name' => $organization->getName()]))
      ->setPageTitle(Crud::PAGE_NEW, 'page.organization_new')
      ->setDefaultSort(['name' => 'ASC'])
      ->setSearchFields(['name'])
      ->setPaginatorPageSize(20)
      ->overrideTemplate('crud/index', 'admin/organization/index.html.twig')
      ->overrideTemplate('crud/detail', 'admin/organization/detail.html.twig');
  }

  public function configureActions(Actions $actions): Actions
  {
    $manages = $this->mayRename(...);

    return parent::configureActions($actions)
      ->disable(Action::DELETE, Action::BATCH_DELETE)
      ->update(Crud::PAGE_INDEX, Action::NEW, static fn (Action $action) => $action->setLabel('action.create_organization')->setIcon('fa fa-plus'))
      ->update(Crud::PAGE_INDEX, Action::DETAIL, static fn (Action $action) => $action->setLabel('action.view')->setIcon('fa fa-eye'))
      ->update(Crud::PAGE_INDEX, Action::EDIT, static fn (Action $action) => $action->setLabel('action.rename')->displayIf($manages))
      ->update(Crud::PAGE_DETAIL, Action::EDIT, static fn (Action $action) => $action->setLabel('action.rename')->setIcon('fa fa-pen')->displayIf($manages));
  }

  public function configureFilters(Filters $filters): Filters
  {
    return $filters
      ->add(TextFilter::new('name', 'field.name'))
      ->add(OrganizationRoleFilter::new('role', 'field.my_role')->forUser($this->currentUser()));
  }

  public function configureFields(string $pageName): iterable
  {
    if ($pageName === Crud::PAGE_INDEX) {
      return [
        TextField::new('name', 'field.name'),
        Field::new('id', 'field.my_role')
          ->setSortable(false)
          ->setTemplatePath('admin/field/organization_role.html.twig'),
        TextField::new('owner.userIdentifier', 'field.owner')->setSortable(false),
        AssociationField::new('members', 'field.direct_members')->setSortable(false),
        AssociationField::new('teams', 'field.teams')->setSortable(false),
        AssociationField::new('sourceGroups', 'field.collections')->setSortable(false),
      ];
    }

    return [
      TextField::new('name', 'field.organization_name')
        ->setFormTypeOptions([
          'empty_data' => '',
          'constraints' => [new NotBlank(), new Length(max: 255)],
          'attr' => ['maxlength' => 255],
        ]),
    ];
  }

  public function createEntity(string $entityFqcn): Organization
  {
    return new Organization('', $this->currentUser());
  }

  public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
  {
    $query = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);

    // An application administrator sees and manages them all.
    return $this->organizations->offeredTo($query, $this->currentUser());
  }

  public function detail(AdminContext $context): KeyValueStore|Response
  {
    if (!$this->currentUser()->isAdministrator() && !$this->organization($context)->hasParticipant($this->currentUser())) {
      throw $this->createNotFoundException();
    }

    return parent::detail($context);
  }

  public function edit(AdminContext $context): KeyValueStore|Response
  {
    $this->requireManager($this->organization($context));

    return parent::edit($context);
  }

  public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
  {
    $this->requireManager($entityInstance);
    parent::updateEntity($entityManager, $entityInstance);
    $this->audit->record(AuditLog::ORGANIZATION_UPDATED, 'organization', $entityInstance->getId(), $entityInstance->getName(), $entityInstance, ['fields' => ['name']]);
  }

  public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
  {
    if ($responseParameters->get('pageName') === Crud::PAGE_DETAIL) {
      $overview = $this->overviewBuilder->build($responseParameters->get('entity')->getInstance(), $this->currentUser());
      foreach ($overview as $key => $value) {
        $responseParameters->set($key, $value);
      }
      // Each saved entry and whether it still applies: the operator may have closed its range since.
      $organization = $responseParameters->get('entity')->getInstance();
      $responseParameters->set('network', [
        'enabled' => $this->networkExceptions->enabled(),
        'ranges' => $this->networkExceptions->ranges(),
        'max' => NetworkExceptions::MAX_ENTRIES,
        'entries' => array_map(fn (string $entry): array => ['entry' => $entry, 'active' => $this->networkExceptions->problem($entry) === null], $organization->getNetworkExceptions()),
      ]);
    }

    return $this->addInlineFilters($responseParameters);
  }

  /** After creating or renaming, open the organization to manage its groups. */
  protected function getRedirectResponseAfterSave(AdminContext $context, string $action): RedirectResponse
  {
    return $this->redirectToRoute('admin_organization_detail', ['entityId' => $context->getEntity()->getPrimaryKeyValue()]);
  }

  private function organization(AdminContext $context): Organization
  {
    $organization = $context->getEntity()->getInstance();
    if (!$organization instanceof Organization) {
      throw $this->createNotFoundException();
    }

    return $organization;
  }

  private function requireManager(Organization $organization): void
  {
    if (!$this->mayRename($organization)) {
      throw $this->createNotFoundException();
    }
  }

  private function mayRename(Organization $organization): bool
  {
    return $organization->isManagedBy($this->currentUser()) || $this->currentUser()->isAdministrator();
  }

  private function currentUser(): User
  {
    $user = $this->getUser();
    if (!$user instanceof User) {
      throw $this->createAccessDeniedException();
    }

    return $user;
  }
}
