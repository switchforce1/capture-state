<?php

namespace App\Controller\Admin;

use App\Builder\SnapshotBuilder;
use App\Entity\Source;
use App\Entity\SourceType;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use App\Repository\SourceRepository;
use Doctrine\ORM\QueryBuilder;
use App\Factory\SourceFactory;
use App\Form\SourceHeaderType;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;

use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class SourceCrudController extends AbstractCrudController
{
    private const ACTION_CREATE_SNAPSHOT = 'create-snapshot';

    public static function getEntityFqcn(): string
    {
        return Source::class;
    }

    public function __construct(private readonly SourceRepository $sourceRepository)
    {
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->overrideTemplate('crud/index', 'admin/source/index.html.twig')->setSearchFields(['label', 'url', 'method', 'sourceGroup.name', 'tags.label'])->setFormThemes([
            'form/source_header.html.twig',
            '@EasyAdmin/crud/form_theme.html.twig',
        ]);
    }

    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        if ($responseParameters->get('pageName') === Crud::PAGE_INDEX) {
            $entities = $responseParameters->get('entities');
            $sourceIds = [];
            foreach ($entities as $entity) {
                if ($entity->isAccessible()) {
                    $sourceIds[] = $entity->getInstance()->getId();
                }
            }

            $snapshotCounts = $this->sourceRepository->countSnapshotsBySource($sourceIds);
            foreach ($entities as $entity) {
                $count = (int) ($snapshotCounts[$entity->getInstance()->getId()] ?? 0);
                $field = $entity->getFields()->getByProperty('snapshotCount');
                $field?->setValue($count);
                $field?->setFormattedValue($count);
            }

            $filterParameters = $this->renderFilters($this->getContext());
            $responseParameters->set('inline_filters_form', $filterParameters->get('filters_form')->createView());
            $responseParameters->set('inline_filters_query', $filterParameters->get('form_action_query_string_as_array'));
        }

        return $responseParameters;
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(TextFilter::new('label', 'Libellé'))
            ->add(TextFilter::new('url', 'URL'))
            ->add(DateTimeFilter::new('createdAt', 'Date de création'))
            ->add(EntityFilter::new('sourceGroup', 'Groupe de sources'))
            ->add(EntityFilter::new('tags', 'Tags'))
            ->add(ChoiceFilter::new('typeCode', 'Type de contenu')->setChoices(SourceType::choices()))
            ->add(ChoiceFilter::new('method', 'Méthode HTTP')->setChoices(array_combine(
                ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'],
                ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS']
            )));
    }

    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        $query = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);
        if ($searchDto->getSort() === []) {
            $alias = $query->getRootAliases()[0];
            $query->addSelect("CASE WHEN $alias.updatedAt IS NULL THEN 1 ELSE 0 END AS HIDDEN unknownUpdateDate")
                ->addOrderBy('unknownUpdateDate', 'ASC')
                ->addOrderBy("$alias.updatedAt", 'DESC')
                ->addOrderBy("$alias.id", 'DESC');
        }

        return $query;
    }

    public function updateEntity(EntityManagerInterface $entityManager, mixed $entityInstance): void
    {
        if ($entityInstance instanceof Source) {
            $entityInstance->markUpdated();
        }

        parent::updateEntity($entityManager, $entityInstance);
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('label')
            ->setLabel('Name')
            ->setMaxLength(40)
            ->setFormTypeOption('attr.placeholder', 'My API source');
        // The code is stored, the label is displayed.
        yield ChoiceField::new('typeCode', 'Type de contenu')
            ->setChoices(SourceType::choices())
            ->setFormTypeOption('placeholder', false)
            ->renderAsBadges()
            ->setHelp('Format de la réponse : il détermine comment la capture est lue et comparée.');
        yield ChoiceField::new('method')
            ->setLabel('HTTP method')
            ->setChoices([
                'GET' => 'GET',
                'POST' => 'POST',
                'PUT' => 'PUT',
                'PATCH' => 'PATCH',
                'DELETE' => 'DELETE',
                'HEAD' => 'HEAD',
                'OPTIONS' => 'OPTIONS',
            ]);
        yield TextField::new('url')
            ->setLabel('URL')
            ->setMaxLength(65)
            ->setHelp('The endpoint that returns the JSON, HTML or XML content to capture.')
            ->setFormTypeOption('attr.placeholder', 'https://example.com/api/data')
            ->setColumns(8);
        yield IntegerField::new('snapshotCount', 'Captures')
            ->setValue(0)
            ->setVirtual(true)
            ->setSortable(false)
            ->onlyOnIndex()
            ->addCssClass('source-snapshot-count');
        yield AssociationField::new('sourceGroup', 'Collection de sources')
            ->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT);
        $source = $pageName === Crud::PAGE_EDIT ? $this->getContext()?->getEntity()->getInstance() : null;
        $owner = $this->getUser();
        yield DateTimeField::new('updatedAt', 'Dernière modification')->onlyOnIndex();
        yield AssociationField::new('tags')
            ->setQueryBuilder(static function (QueryBuilder $query) use ($owner, $source): QueryBuilder {
                $alias = $query->getRootAliases()[0];
                $query->andWhere($source instanceof Source && $source->getId() !== null
                    ? "$alias.owner = :owner OR :source MEMBER OF $alias.sources"
                    : "$alias.owner = :owner");
                $query->setParameter('owner', $owner);
                if ($source instanceof Source && $source->getId() !== null) {
                    $query->setParameter('source', $source);
                }

                return $query;
            });
        yield FormField::addFieldset('Request parameters', 'fa fa-sliders')
            ->collapsible()
            ->renderCollapsed();
        yield CollectionField::new('headerEntries', 'Headers')
            ->setEntryType(SourceHeaderType::class)
            ->setEntryIsComplex()
            ->setEntryToStringMethod(static function (mixed $entry): string {
                if (!is_array($entry)) {
                    return 'New header';
                }

                $key = trim((string) ($entry['key'] ?? ''));
                $value = trim((string) ($entry['value'] ?? ''));

                if ($key === '') {
                    return 'New header';
                }

                return $value === '' ? $key : sprintf('%s: %s', $key, $value);
            })
            ->setHelp('Add one header per row. Start typing a common header name to see suggestions.')
            ->onlyOnForms();
        yield TextareaField::new('headers')
            ->setLabel('Headers (stored JSON)')
            ->onlyOnDetail();
        yield TextareaField::new('cookies')
            ->hideOnIndex()
            ->setLabel('Cookies')
            ->setNumOfRows(4)
            ->setColumns(6)
            ->setHelp('Optional JSON object, e.g. {"session":"token"}')
            ->setFormTypeOption('attr.placeholder', '{"session":"token"}');
        yield TextareaField::new('query')
            ->hideOnIndex()
            ->setLabel('Query parameters')
            ->setNumOfRows(3)
            ->setColumns(6)
            ->setHelp('Optional JSON object, e.g. {"page":1}')
            ->setFormTypeOption('attr.placeholder', '{"page":1}');
        yield TextareaField::new('body')
            ->hideOnIndex()
            ->setLabel('Request body')
            ->setNumOfRows(5)
            ->setColumns(6)
            ->setHelp('Optional raw request body. Use the advanced options for JSON bodies.')
            ->setFormTypeOption('attr.placeholder', 'Request payload');
        yield TextareaField::new('options')
            ->hideOnIndex()
            ->setLabel('Advanced HTTP options')
            ->setNumOfRows(5)
            ->setColumns(12)
            ->setHelp('Optional JSON object for Symfony HttpClient options, e.g. {"auth_bearer":"token"}')
            ->setFormTypeOption('attr.placeholder', '{"auth_bearer":"token"}');
    }

    public function configureActions(Actions $actions): Actions
    {
        $createSnapshotAction = Action::new('CreateSnapshot', 'Create snapshot')
            ->setIcon('fa fa-camera')
            ->setTemplatePath('admin/security/capture_action.html.twig')
            ->askConfirmation('Voulez-vous lancer une capture pour cette source ?', 'Lancer la capture')
            ->linkToCrudAction('createSnapshotAction');
        $testEndpointAction = Action::new('testEndpoint', 'Test endpoint')
            ->setIcon('fa fa-plug')
            ->setTemplatePath('admin/security/capture_action.html.twig')
            ->linkToCrudAction('testEndpointAction');
        $duplicateAction = Action::new('duplicate', 'Duplicate')
            ->setIcon('fa fa-copy')
            ->setTemplatePath('admin/security/capture_action.html.twig')
            ->askConfirmation('Voulez-vous dupliquer cette source ?', 'Dupliquer')
            ->linkToCrudAction('duplicateAction');
        $createSelectedSnapshotsAction = Action::new('createSelectedSnapshots', 'Create snapshot')
            ->setIcon('fa fa-camera')
            ->linkToCrudAction('createSelectedSnapshots');
        $snapshotsAction = Action::new('sourceSnapshots', 'Voir les captures')
            ->setIcon('fa fa-camera')
            ->linkToRoute('admin_snapshot_index', static fn (Source $source): array => RelatedListLink::filter('source', $source->getId()));
        $comparisonsAction = Action::new('sourceComparisons', 'Voir les comparaisons')
            ->setIcon('fa fa-binoculars')
            ->linkToRoute('admin_comparison_index', static fn (Source $source): array => RelatedListLink::filter('source', $source->getId()));

        return parent::configureActions($actions)
            ->add(Crud::PAGE_INDEX, $createSnapshotAction)
            ->add(Crud::PAGE_INDEX, $duplicateAction)
            ->add(Crud::PAGE_INDEX, $snapshotsAction)
            ->add(Crud::PAGE_DETAIL, $snapshotsAction)
            ->add(Crud::PAGE_DETAIL, $comparisonsAction)
            ->add(Crud::PAGE_EDIT, $testEndpointAction)
        ;
    }

    #[AdminRoute('/{id}/duplicate', name: 'duplicate', options: ['methods' => ['POST']])]
    #[IsCsrfTokenValid('capture_action')]
    public function duplicateAction(AdminContext $adminContext, SourceFactory $sourceFactory)
    {
        $id = $adminContext->getRequest()->attributes->get('id')
            ?? $adminContext->getRequest()->query->get('entityId');
        /** @var Source $source */
        $source = $this->container->get('doctrine')
            ->getRepository(Source::class)
            ->find($id) ?? throw $this->createNotFoundException();

        $duplicate = $sourceFactory->duplicate($source);
        $this->persistEntity(
            $this->container->get('doctrine')->getManagerForClass(Source::class),
            $duplicate,
        );
        $this->addFlash('success', sprintf('Source "%s" duplicated.', $source->getLabel()));

        return $this->redirect($this->container->get(AdminUrlGenerator::class)
            ->setController(SourceCrudController::class)
            ->setAction(Action::INDEX)
            ->generateUrl());
    }

    #[AdminRoute('/{id}/create-snapshot', name: 'create_snapshot', options: ['methods' => ['POST']])]
    #[IsCsrfTokenValid('capture_action')]
    public function createSnapshotAction(AdminContext $adminContext, SnapshotBuilder $snapshotBuilder)
    {
        $id = $adminContext->getRequest()->attributes->get('id')
            ?? $adminContext->getRequest()->query->get('entityId');
        /** @var Source $source */
        $source = $this->container->get('doctrine')
            ->getRepository(Source::class)
            ->find($id) ?? throw $this->createNotFoundException();

        try {
            $snapshot = $snapshotBuilder->buildSnapshot($source);
            if ($snapshot === null) {
                throw new \RuntimeException('The endpoint did not return a snapshot.');
            }
        } catch (\RuntimeException $exception) {
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirect($this->container->get(AdminUrlGenerator::class)
                ->setController(SourceCrudController::class)
                ->setAction(Action::INDEX)
                ->generateUrl());
        }

        $this->persistEntity($this->container->get('doctrine')->getManagerForClass($adminContext->getEntity()->getFqcn()), $snapshot);
        $this->addFlash('success', 'Snapshot created');


        $url = $this->container->get(AdminUrlGenerator::class)
            ->setController(SourceCrudController::class)
            ->setAction(Action::INDEX)
            ->generateUrl();

        return $this->redirect($url);
    }

    #[AdminRoute('/{id}/test-endpoint', name: 'test_endpoint', options: ['methods' => ['POST']])]
    #[IsCsrfTokenValid('capture_action')]
    public function testEndpointAction(AdminContext $adminContext, SnapshotBuilder $snapshotBuilder)
    {
        /** @var Source $source */
        $source = $adminContext->getEntity()->getInstance();
        if (!$source instanceof Source) {
            throw $this->createNotFoundException();
        }

        try {
            if ($snapshotBuilder->buildSnapshot($source) === null) {
                throw new \RuntimeException('The endpoint did not return a snapshot.');
            }
            $this->addFlash('success', sprintf('Endpoint "%s" responded successfully.', $source->getLabel()));
        } catch (\Throwable $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirect($this->container->get(AdminUrlGenerator::class)
            ->setController(SourceCrudController::class)
            ->setAction(Action::EDIT)
            ->setEntityId($source->getId())
            ->generateUrl());
    }

    /**
     * @param AdminContext $adminContext
     * @param SnapshotBuilder $snapshotBuilder
     * @return void
     */
    public function createSelectedSnapshots(AdminContext $adminContext, SnapshotBuilder $snapshotBuilder)
    {

    }
}
