<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Environment;
use App\Entity\Organization;
use App\Entity\Team;
use App\Entity\User;
use App\Form\EnvironmentVariableType;
use App\Repository\EnvironmentRepository;
use App\Repository\OrganizationRepository;
use App\Translation\TranslatesMessages;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Environments (dev, staging, prod) and their variables, see Environment. Each
 * belongs to the user who creates it, who may share it with one of their
 * organizations, one of their groups, or both; secrets are written here and
 * never shown again.
 */
class EnvironmentCrudController extends AbstractCrudController
{
  use InlineFilters;
  use TranslatesMessages;

  public function __construct(private readonly Workspace $workspace)
  {
  }

  public static function getEntityFqcn(): string
  {
    return Environment::class;
  }

  public function configureCrud(Crud $crud): Crud
  {
    return $crud
      ->setEntityLabelInSingular('environment.entity.singular')
      ->setEntityLabelInPlural('environment.entity.plural')
      ->setDefaultSort(['name' => 'ASC'])
      ->setFormThemes(['form/environment.html.twig', '@EasyAdmin/crud/form_theme.html.twig']);
  }

  public function createEntity(string $entityFqcn): Environment
  {
    $user = $this->getUser();

    // Proposed for the current organization; the form shows it and may change it.
    return (new Environment())->setOwner($user instanceof User ? $user : null)->setOrganization($this->workspace->organization());
  }

  /** Only those shared with the user: the filter also lets through those used by what they see. */
  public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
  {
    return $this->repository()->sharedWith(parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters), $this->currentUser());
  }

  public function detail(AdminContext $context): KeyValueStore|Response
  {
    $this->requireShared($context->getEntity()->getInstance());

    return parent::detail($context);
  }

  public function edit(AdminContext $context): KeyValueStore|Response
  {
    $this->requireShared($context->getEntity()->getInstance());

    return parent::edit($context);
  }

  public function delete(AdminContext $context): KeyValueStore|Response
  {
    $this->requireShared($context->getEntity()->getInstance());

    return parent::delete($context);
  }

  public function updateEntity(EntityManagerInterface $entityManager, mixed $entityInstance): void
  {
    $this->requireShared($entityInstance);
    parent::updateEntity($entityManager, $entityInstance);
  }

  public function deleteEntity(EntityManagerInterface $entityManager, mixed $entityInstance): void
  {
    $this->requireShared($entityInstance);
    parent::deleteEntity($entityManager, $entityInstance);
  }

  public function configureFilters(Filters $filters): Filters
  {
    // Organizations and groups are outside the capture_access filter: only the user's.
    return $filters
      ->add(TextFilter::new('name', 'field.name'))
      ->add(EntityFilter::new('organization', 'field.organization')
        ->setFormTypeOption('value_type_options.query_builder', fn (OrganizationRepository $organizations): QueryBuilder => $this->organizations($organizations))
        ->setFormTypeOption('value_type_options.choice_label', 'name'))
      ->add(EntityFilter::new('team', 'field.team')
        ->setFormTypeOption('value_type_options.query_builder', fn (EntityRepository $teams): QueryBuilder => $this->teams($teams))
        ->setFormTypeOption('value_type_options.choice_label', 'name'));
  }

  public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
  {
    return $this->addInlineFilters($responseParameters);
  }

  public function configureFields(string $pageName): iterable
  {
    // Whoever sees an environment may change its variables; only its creator whom it is shared with.
    $instance = $this->getContext()?->getEntity()->getInstance();
    $sharing = !$instance instanceof Environment || $instance->getOwner() === null || $instance->getOwner() === $this->getUser();
    yield TextField::new('name', 'field.name')
      ->setHelp('environment.name_help')
      ->setFormTypeOption('attr', ['placeholder' => 'staging', 'maxlength' => 50])
      ->setColumns(4);
    yield AssociationField::new('organization', 'field.organization')
      ->setHelp('environment.organization_help')
      ->setQueryBuilder(fn (QueryBuilder $queryBuilder): QueryBuilder => $this->organizations($queryBuilder))
      ->setFormTypeOption('choice_label', 'name')
      ->formatValue(static fn (?Organization $organization): ?string => $organization?->getName())
      ->setDisabled(!$sharing)
      ->setColumns(4);
    yield AssociationField::new('team', 'field.team')
      ->setHelp('environment.team_help')
      ->setQueryBuilder(fn (QueryBuilder $queryBuilder): QueryBuilder => $this->teams($queryBuilder))
      ->setFormTypeOption('choice_label', static fn (Team $team): string => $team->getOrganization()->getName().' · '.$team->getName())
      ->formatValue(static fn (?Team $team): ?string => $team?->getName())
      ->setDisabled(!$sharing)
      ->setColumns(4);
    yield AssociationField::new('owner', 'field.owner')
      ->formatValue(static fn (?User $owner): ?string => $owner?->getUserIdentifier())
      ->hideOnForm();
    yield CollectionField::new('variableEntries', 'environment.variables')
      ->setEntryType(EnvironmentVariableType::class)
      // A table edited in a modal: templates/form/environment.html.twig.
      ->setEntryIsComplex()
      ->setHelp('environment.variables_help')
      ->setFormTypeOption('error_bubbling', false)
      ->onlyOnForms()
      ->setColumns(12);
    // Names and plain values only: a secret's value never leaves the server.
    yield Field::new('variables', 'environment.variables')
      ->setTemplatePath('admin/field/environment_variables.html.twig')
      ->hideOnForm();
    yield DateTimeField::new('updatedAt', 'field.updated_at')->hideOnForm();
  }

  /** The organizations the user owns or takes part in, directly or through a group; all of them for an application administrator. */
  private function organizations(QueryBuilder|OrganizationRepository $source): QueryBuilder
  {
    $user = $this->getUser();
    if ($source instanceof OrganizationRepository) {
      $source = $source->createQueryBuilder('organization');
    }
    $repository = $this->container->get('doctrine')->getRepository(Organization::class);
    \assert($repository instanceof OrganizationRepository && $user instanceof User);

    return $repository->offeredTo($source, $user)->orderBy($source->getRootAliases()[0].'.name');
  }

  /** The groups the user belongs to, and those of the organizations they own; all of them for an application administrator. */
  private function teams(QueryBuilder|EntityRepository $source): QueryBuilder
  {
    if ($source instanceof EntityRepository) {
      $source = $source->createQueryBuilder('team');
    }
    $alias = $source->getRootAliases()[0];

    $source->join("$alias.organization", 'team_organization');
    if (!$this->currentUser()->isAdministrator()) {
      $source->andWhere(":team_user MEMBER OF $alias.members OR team_organization.owner = :team_user")
        ->setParameter('team_user', $this->getUser());
    }

    return $source
      ->orderBy('team_organization.name')
      ->addOrderBy("$alias.name");
  }

  private function requireShared(mixed $environment): void
  {
    if (!$environment instanceof Environment || !$environment->isSharedWith($this->currentUser())) {
      throw $this->createNotFoundException();
    }
  }

  private function currentUser(): User
  {
    $user = $this->getUser();
    \assert($user instanceof User);

    return $user;
  }

  private function repository(): EnvironmentRepository
  {
    $repository = $this->container->get('doctrine')->getRepository(Environment::class);
    \assert($repository instanceof EnvironmentRepository);

    return $repository;
  }
}
