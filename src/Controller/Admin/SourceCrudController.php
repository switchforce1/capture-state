<?php

namespace App\Controller\Admin;

use App\Entity\Tag;
use App\Entity\User;
use App\Organization\CollectionAccess;
use App\Builder\SnapshotBuilder;
use App\Check\JsonSchemaChecker;
use App\Entity\Source;
use App\Entity\SourceFolder;
use App\Entity\SourceGroup;
use App\Entity\SourceType;
use App\Repository\TagRepository;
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
use App\Builder\SourceTimelineBuilder;
use App\Repository\SourceRepository;
use Doctrine\ORM\QueryBuilder;
use App\Factory\SourceFactory;
use App\Form\SourceHeaderType;
use App\Identifier\Uuids;
use App\Translation\TranslatesMessages;
use App\Translation\UserRuntimeException;
use App\Workspace\Workspace;
use Symfony\Component\Translation\TranslatableMessage;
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

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class SourceCrudController extends AbstractCrudController
{
    use InlineFilters;
    use TranslatesMessages;
    use EditorActions;

    private const ACTION_CREATE_SNAPSHOT = 'create-snapshot';

    public static function getEntityFqcn(): string
    {
        return Source::class;
    }

    public function __construct(
        private readonly SourceRepository $sourceRepository,
        private readonly SourceTimelineBuilder $timelineBuilder,
        private readonly Workspace $workspace,
    ) {
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.source.singular')
            ->setEntityLabelInPlural('entity.source.plural')
            ->overrideTemplate('crud/index', 'admin/source/index.html.twig')
            ->overrideTemplate('crud/detail', 'admin/source/detail.html.twig')
            ->overrideTemplate('crud/edit', 'admin/source/edit.html.twig')->setSearchFields(['label', 'url', 'method', 'sourceGroup.name', 'tags.label'])->setFormThemes([
            'form/source_header.html.twig',
            '@EasyAdmin/crud/form_theme.html.twig',
        ]);
    }

    /** From a collection's page: ?sourceGroup= or ?folder= fills its collection and folder. */
    public function createEntity(string $entityFqcn): Source
    {
        $source = new Source();
        $query = $this->getContext()?->getRequest()->query;
        $doctrine = $this->container->get('doctrine');
        // findOneBy(), unlike find(), goes through the capture_access filter.
        $folder = $doctrine->getRepository(SourceFolder::class)->findOneBy(['uuid' => Uuids::valid($query?->getString('folder'))]);
        $group = $folder?->getSourceGroup()
            ?? $doctrine->getRepository(SourceGroup::class)->findOneBy(['uuid' => Uuids::valid($query?->getString('sourceGroup'))]);
        if ($group !== null) {
            $source->setSourceGroup($group);
            $source->setFolder($folder);
        }
        // The source a monitoring request described, see CaptureScheduleCrudController::planWithAi(): saved only by the user.
        if ($query?->getString('label') !== '') {
            $source->setLabel(mb_substr($query->getString('label'), 0, 255));
        }
        if (preg_match('#^https?://#i', (string) $query?->getString('url'))) {
            $source->setUrl(mb_substr($query->getString('url'), 0, 2000));
        }
        if (in_array($query?->getString('type'), [SourceType::JSON_URL->value, SourceType::HTML_URL->value, SourceType::XML_URL->value], true)) {
            $source->setTypeCode($query->getString('type'));
        }

        return $source;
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
        }
        // Response times, statuses and changes of the latest captures, see templates/admin/source/_timeline.html.twig.
        if ($responseParameters->get('pageName') === Crud::PAGE_DETAIL && ($detailed = $responseParameters->get('entity')?->getInstance()) instanceof Source) {
            $responseParameters->set('source_timeline', $this->timelineBuilder->build($detailed));
        }
        // Reached from a collection's folders: the back link goes there, see templates/admin/crud/_back_link.html.twig.
        $entity = $responseParameters->get('entity');
        $source = $entity?->getInstance();
        if ($source instanceof Source) {
            $back = $this->collectionBack($source);
            $responseParameters->set('cs_back', $back);
            // EasyAdmin's links drop the query: "Edit" keeps the way back.
            $edit = $back === null ? null : $entity->getActions()->get(Action::EDIT);
            if ($edit !== null && !$edit->isActionGroup() && $edit->getLinkUrl() !== null) {
                $edit->setLinkUrl($edit->getLinkUrl().(str_contains($edit->getLinkUrl(), '?') ? '&' : '?').'back=collection');
            }
        }

        return $this->addInlineFilters($responseParameters);
    }

    /**
     * From a collection's folders (?folder=, ?sourceGroup= or ?back=collection), saving
     * goes back to that collection, on the source, rather than to the list of sources;
     * "save and add another" stays in the same folder.
     */
    protected function getRedirectResponseAfterSave(AdminContext $context, string $action): RedirectResponse
    {
        $source = $context->getEntity()->getInstance();
        $back = $source instanceof Source ? $this->collectionBack($source) : null;
        if ($back === null) {
            return parent::getRedirectResponseAfterSave($context, $action);
        }
        $urls = $this->container->get(AdminUrlGenerator::class)->unsetAll()->setController(self::class);

        return match ($context->getRequest()->request->all()['ea']['newForm']['btn'] ?? Action::SAVE_AND_RETURN) {
            Action::SAVE_AND_CONTINUE => $this->redirect($urls->setAction(Action::EDIT)->setEntityId($source->getUuid())->set('back', 'collection')->generateUrl()),
            Action::SAVE_AND_ADD_ANOTHER => $this->redirect($urls->setAction(Action::NEW)
                ->set($source->getFolder() === null ? 'sourceGroup' : 'folder', $source->getFolder()?->getUuid() ?? $source->getSourceGroup()?->getUuid())
                ->generateUrl()),
            default => $this->redirect($back['url']),
        };
    }

    /** @return array{url: string, label: string}|null the collection, on the source's folder, when the page was opened from there */
    private function collectionBack(Source $source): ?array
    {
        $query = $this->getContext()?->getRequest()->query;
        $group = $source->getSourceGroup();
        if ($query === null || $group === null || ($query->get('back') !== 'collection' && !$query->has('folder') && !$query->has('sourceGroup'))) {
            return null;
        }
        $folder = $source->getFolder();
        $anchor = match (true) {
            $source->getId() !== null => '#source-'.$source->getUuid(),
            $folder !== null => '#folder-'.$folder->getUuid(),
            default => '#folders',
        };

        return [
            'url' => $this->generateUrl('admin_source_group_detail', array_filter([
                'entityId' => $group->getUuid(),
                'folder' => $folder?->getUuid(),
                'source' => $source->getId() === null ? null : $source->getUuid(),
            ])).$anchor,
            'label' => $folder === null ? (string) $group->getName() : $group->getName().' / '.$folder,
        ];
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(TextFilter::new('label', 'field.label'))
            ->add(TextFilter::new('url', 'field.url'))
            ->add(DateTimeFilter::new('createdAt', 'field.created_at'))
            ->add(EntityFilter::new('sourceGroup', 'field.source_group'))
            ->add(EntityFilter::new('folder', 'field.folder')
                ->setFormTypeOption('value_type_options.choice_label', static fn (SourceFolder $folder): string => $folder->getSourceGroup()->getName().' · '.$folder))
            ->add(EntityFilter::new('tags', 'field.tags'))
            ->add(ChoiceFilter::new('typeCode', 'field.source_type')->setChoices(SourceType::choices()))
            ->add(ChoiceFilter::new('method', 'field.method')->setChoices(array_combine(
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
            ->setLabel('field.name')
            ->setMaxLength(40)
            ->setFormTypeOption('attr.placeholder', 'field.source_name_placeholder');
        // The code is stored, the label is displayed.
        yield ChoiceField::new('typeCode', 'field.source_type')
            ->setChoices(SourceType::choices())
            ->setFormTypeOption('placeholder', false)
            ->renderAsBadges()
            ->setHelp('field.source_type_help');
        yield ChoiceField::new('method')
            ->setLabel('field.method')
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
            ->setLabel('field.url')
            ->setMaxLength(65)
            ->setHelp('field.url_help')
            ->setFormTypeOption('attr.placeholder', 'https://example.com/api/data')
            ->setColumns(8);
        yield IntegerField::new('snapshotCount', 'field.snapshot_count')
            ->setValue(0)
            ->setVirtual(true)
            ->setSortable(false)
            ->onlyOnIndex()
            ->addCssClass('source-snapshot-count');
        yield AssociationField::new('sourceGroup', 'field.source_group')
            // On the list, its folder below the collection.
            ->setTemplatePath('admin/field/source_collection.html.twig')
            ->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT)
            ->setFormTypeOption('attr', ['data-cs-source-group' => '']);
        $source = $pageName === Crud::PAGE_EDIT ? $this->getContext()?->getEntity()->getInstance() : null;
        // Folders of the collection only: assets/js/admin/source-folder.js hides the
        // others when the collection changes, Source::validateFolder() refuses them.
        $group = $source instanceof Source ? $source->getSourceGroup() : null;
        yield AssociationField::new('folder', 'field.folder')
            ->renderAsNativeWidget()
            ->setRequired(false)
            ->setHelp('field.folder_help')
            ->setQueryBuilder(static function (QueryBuilder $query) use ($group): QueryBuilder {
                $alias = $query->getRootAliases()[0];
                if ($group !== null) {
                    $query->andWhere("$alias.sourceGroup = :folder_group")->setParameter('folder_group', $group);
                }

                return $query->join("$alias.sourceGroup", 'folder_collection')->orderBy('folder_collection.name')->addOrderBy("$alias.id");
            })
            ->setFormTypeOption('choice_label', static fn (SourceFolder $folder): string => $group === null ? $folder->getSourceGroup()->getName().' · '.$folder : (string) $folder)
            ->setFormTypeOption('choice_attr', static fn (SourceFolder $folder): array => ['data-collection' => $folder->getSourceGroup()->getUuid()])
            ->setFormTypeOption('placeholder', 'field.folder_root')
            ->setFormTypeOption('attr', ['data-cs-source-folder' => ''])
            ->formatValue(static fn (?SourceFolder $folder): ?string => $folder === null ? null : (string) $folder)
            ->setSortable(false)
            ->hideOnIndex();
        yield $this->permissionsField()->hideOnForm();
        $owner = $this->getUser();
        yield DateTimeField::new('updatedAt', 'field.updated_at')->onlyOnIndex();
        yield AssociationField::new('tags', 'field.tags')
            ->setQueryBuilder(function (QueryBuilder $query) use ($owner, $source): QueryBuilder {
                $tags = $this->container->get('doctrine')->getRepository(Tag::class);
                \assert($tags instanceof TagRepository && $owner instanceof User);

                return $tags->offeredTo($query, $owner, $source instanceof Source ? $source : null);
            });
        yield FormField::addFieldset('field.request_parameters', 'fa fa-sliders')
            ->collapsible()
            ->renderCollapsed();
        yield CollectionField::new('headerEntries', 'field.headers')
            ->setEntryType(SourceHeaderType::class)
            ->setEntryIsComplex()
            ->setEntryToStringMethod(function (mixed $entry): string {
                if (!is_array($entry)) {
                    return $this->trans('field.new_header');
                }

                $key = trim((string) ($entry['key'] ?? ''));
                $value = trim((string) ($entry['value'] ?? ''));

                if ($key === '') {
                    return $this->trans('field.new_header');
                }

                return $value === '' ? $key : sprintf('%s: %s', $key, $value);
            })
            ->setHelp('field.headers_help')
            ->onlyOnForms();
        yield TextareaField::new('headers')
            ->setLabel('field.headers_stored')
            ->onlyOnDetail();
        yield TextareaField::new('cookies')
            ->hideOnIndex()
            ->setLabel('field.cookies')
            ->setNumOfRows(4)
            ->setColumns(6)
            ->setHelp(new TranslatableMessage('field.json_object_help', ['example' => '{"session":"token"}']))
            ->setFormTypeOption('attr.placeholder', '{"session":"token"}');
        yield TextareaField::new('query')
            ->hideOnIndex()
            ->setLabel('field.query')
            ->setNumOfRows(3)
            ->setColumns(6)
            ->setHelp(new TranslatableMessage('field.json_object_help', ['example' => '{"page":1}']))
            ->setFormTypeOption('attr.placeholder', '{"page":1}');
        yield TextareaField::new('body')
            ->hideOnIndex()
            ->setLabel('field.body')
            ->setNumOfRows(5)
            ->setColumns(6)
            ->setHelp('field.body_help')
            ->setFormTypeOption('attr.placeholder', 'field.body_placeholder');
        yield TextareaField::new('options')
            ->hideOnIndex()
            ->setLabel('field.options')
            ->setNumOfRows(5)
            ->setColumns(12)
            ->setHelp(new TranslatableMessage('field.options_help', ['example' => '{"auth_bearer":"token"}']))
            ->setFormTypeOption('attr.placeholder', '{"auth_bearer":"token"}');
        // Added to those of the collection, see App\Comparison\ComparisonRules.
        yield FormField::addFieldset('field.comparison_rules', 'fa fa-filter');
        yield TextareaField::new('comparisonRulesText', 'field.comparison_rules')
            ->setRequired(false)
            ->setNumOfRows(5)
            ->setHelp('field.comparison_rules_help')
            ->setFormTypeOption('attr', ['placeholder' => "ignore data.meta.generatedAt\nnumber items[*].price 1%\ndate **.updatedAt 5m\nunordered items id", 'spellcheck' => 'false', 'class' => 'font-monospace'])
            ->hideOnIndex()
            ->setTemplatePath('admin/field/comparison_rules.html.twig')
            ->setColumns(12);
        // Used by the verification "conforms to the JSON schema" of the schedules, see App\Check\CheckRule.
        yield FormField::addFieldset('field.response_schema', 'fa fa-file-code')
            ->collapsible()
            ->renderCollapsed();
        yield TextareaField::new('responseSchema', 'field.response_schema')
            ->setRequired(false)
            ->setNumOfRows(8)
            ->setHelp('field.response_schema_help')
            ->setFormTypeOption('attr', ['placeholder' => '{"type": "object", "required": ["id"]}', 'spellcheck' => 'false', 'class' => 'font-monospace', 'maxlength' => JsonSchemaChecker::MAX_LENGTH])
            ->hideOnIndex()
            ->setColumns(12);
    }

    public function configureActions(Actions $actions): Actions
    {
        $createSnapshotAction = Action::new('CreateSnapshot', 'action.capture')
            ->setIcon('fa fa-camera')
            ->setTemplatePath('admin/security/capture_action.html.twig')
            ->askConfirmation(new TranslatableMessage('confirm.capture_source'), new TranslatableMessage('confirm.capture_button'))
            ->linkToCrudAction('createSnapshotAction');
        $testEndpointAction = Action::new('testEndpoint', 'action.test_endpoint')
            ->setIcon('fa fa-plug')
            ->setTemplatePath('admin/security/capture_action.html.twig')
            // Its own form: without this, EasyAdmin binds the button to the edit form, which it would save.
            ->renderAsForm()
            // The edit and detail pages show the preview in a modal (assets/js/admin/source-test.js).
            ->setHtmlAttributes(['data-cs-source-test' => ''])
            ->linkToCrudAction('testEndpointAction');
        $duplicateAction = Action::new('duplicate', 'action.duplicate')
            ->setIcon('fa fa-copy')
            ->setTemplatePath('admin/security/capture_action.html.twig')
            ->askConfirmation(new TranslatableMessage('confirm.duplicate_source'), new TranslatableMessage('action.duplicate'))
            ->linkToCrudAction('duplicateAction');
        $createSelectedSnapshotsAction = Action::new('createSelectedSnapshots', 'action.capture')
            ->setIcon('fa fa-camera')
            ->linkToCrudAction('createSelectedSnapshots');
        $snapshotsAction = Action::new('sourceSnapshots', 'action.view_snapshots')
            ->setIcon('fa fa-camera')
            ->linkToRoute('admin_snapshot_index', static fn (Source $source): array => RelatedListLink::filter('source', $source->getUuid()));
        // Only a "web page" source holds journeys.
        $isWebPage = static fn (Source $source): bool => $source->getType() === SourceType::WEB_PAGE;
        $journeysAction = Action::new('sourceJourneys', 'journey.action.view')
            ->setIcon('fa fa-route')
            ->displayIf($isWebPage)
            ->linkToRoute('admin_web_journey_index', static fn (Source $source): array => RelatedListLink::filter('source', $source->getUuid()));
        $newJourneyAction = Action::new('newJourney', 'journey.action.new')
            ->setIcon('fa fa-plus')
            ->displayIf($isWebPage)
            ->linkToRoute('admin_web_journey_new', static fn (Source $source): array => ['source' => $source->getUuid()]);
        $comparisonsAction = Action::new('sourceComparisons', 'action.view_comparisons')
            ->setIcon('fa fa-binoculars')
            ->linkToRoute('admin_comparison_index', static fn (Source $source): array => RelatedListLink::filter('source', $source->getUuid()));

        return $this->forEditorsOnly(parent::configureActions($actions)
            ->add(Crud::PAGE_INDEX, $createSnapshotAction)
            ->add(Crud::PAGE_INDEX, $this->permissionsAction('source'))
            ->add(Crud::PAGE_DETAIL, $this->permissionsAction('source'))
            ->add(Crud::PAGE_INDEX, $duplicateAction)
            ->add(Crud::PAGE_INDEX, $snapshotsAction)
            ->add(Crud::PAGE_DETAIL, $snapshotsAction)
            ->add(Crud::PAGE_DETAIL, $comparisonsAction)
            ->add(Crud::PAGE_INDEX, $journeysAction)
            ->add(Crud::PAGE_DETAIL, $journeysAction)
            ->add(Crud::PAGE_DETAIL, $newJourneyAction)
            ->add(Crud::PAGE_EDIT, $journeysAction)
            ->add(Crud::PAGE_DETAIL, $testEndpointAction)
            ->add(Crud::PAGE_EDIT, $testEndpointAction), ['CreateSnapshot', 'duplicate', 'testEndpoint']);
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
            ->findOneBy(['uuid' => Uuids::valid($id)]) ?? throw $this->createNotFoundException();

        $duplicate = $sourceFactory->duplicate($source, $this->trans('field.copy_of', ['name' => (string) $source->getLabel()]));
        $this->persistEntity(
            $this->container->get('doctrine')->getManagerForClass(Source::class),
            $duplicate,
        );
        $this->flash('success', 'flash.source_duplicated', ['name' => (string) $source->getLabel()]);

        return $this->redirect($this->container->get(AdminUrlGenerator::class)
            ->setController(SourceCrudController::class)
            ->setAction(Action::INDEX)
            ->generateUrl());
    }

    #[AdminRoute('/{id}/create-snapshot', name: 'create_snapshot', options: ['methods' => ['POST']])]
    #[IsCsrfTokenValid('capture_action')]
    public function createSnapshotAction(AdminContext $adminContext, SnapshotBuilder $snapshotBuilder, CollectionAccess $access)
    {
        $id = $adminContext->getRequest()->attributes->get('id')
            ?? $adminContext->getRequest()->query->get('entityId');
        /** @var Source $source */
        $source = $this->container->get('doctrine')
            ->getRepository(Source::class)
            ->findOneBy(['uuid' => Uuids::valid($id)]) ?? throw $this->createNotFoundException();
        // Before the request leaves: a viewer of the collection does not capture.
        $access->denyUnlessActionable($source);

        try {
            $snapshot = $snapshotBuilder->buildSnapshot($source, null, $this->chosenEnvironment($source, $adminContext->getRequest()));
            if ($snapshot === null) {
                throw new UserRuntimeException('error.no_snapshot');
            }
        } catch (\RuntimeException $exception) {
            $this->addFlash('danger', $this->errorMessage($exception));

            return $this->redirect($this->container->get(AdminUrlGenerator::class)
                ->setController(SourceCrudController::class)
                ->setAction(Action::INDEX)
                ->generateUrl());
        }

        $this->persistEntity($this->container->get('doctrine')->getManagerForClass($adminContext->getEntity()->getFqcn()), $snapshot);
        if ($snapshot->getStatusCode() >= 400) {
            $this->flash('warning', 'flash.snapshot_created_http_error', ['status' => $snapshot->getStatusCode()]);
        } else {
            $this->flash('success', 'flash.snapshot_created');
        }


        $url = $this->container->get(AdminUrlGenerator::class)
            ->setController(SourceCrudController::class)
            ->setAction(Action::INDEX)
            ->generateUrl();

        return $this->redirect($url);
    }

    /**
     * Sends the saved request of the source and shows what its capture would
     * hold (status, headers, content), without recording anything: the preview
     * alone for the modal of the edit and detail pages, a whole page otherwise.
     */
    #[AdminRoute('/{id}/test-endpoint', name: 'test_endpoint', options: ['methods' => ['POST']])]
    #[IsCsrfTokenValid('capture_action')]
    public function testEndpointAction(AdminContext $adminContext, SnapshotBuilder $snapshotBuilder, CollectionAccess $access): Response
    {
        $source = $adminContext->getEntity()->getInstance();
        if (!$source instanceof Source) {
            throw $this->createNotFoundException();
        }
        // It sends the saved request, secrets included: not for a viewer.
        $access->denyUnlessActionable($source);

        $preview = null;
        $error = null;
        $environment = $this->chosenEnvironment($source, $adminContext->getRequest()) ?? $source->getSourceGroup()?->getDefaultEnvironment();
        try {
            $preview = $snapshotBuilder->buildSnapshot($source, null, $environment)
                ?? throw new UserRuntimeException('error.no_snapshot');
        } catch (\Throwable $exception) {
            $error = $this->errorMessage($exception);
        }

        $urls = $this->container->get(AdminUrlGenerator::class)
            ->setController(SourceCrudController::class)
            ->setEntityId($source->getUuid());

        $template = $adminContext->getRequest()->isXmlHttpRequest()
            ? 'admin/source/_test_endpoint.html.twig'
            : 'admin/source/test_endpoint.html.twig';

        return $this->render($template, [
            'source' => $source,
            'preview' => $preview,
            'error' => $error,
            'edit_url' => (clone $urls)->setAction(Action::EDIT)->generateUrl(),
            'test_url' => (clone $urls)->setAction('testEndpointAction')->generateUrl(),
            'capture_url' => (clone $urls)->setAction('createSnapshotAction')->generateUrl(),
            'environment' => $environment,
            'environments' => $this->container->get('doctrine')->getRepository(\App\Entity\Environment::class)->visible($this->getUser()),
        ]);
    }

    /** The environment posted with a capture or a test, among those the user sees, else the current one; none for the collection's default. */
    private function chosenEnvironment(Source $source, \Symfony\Component\HttpFoundation\Request $request): ?\App\Entity\Environment
    {
        $uuid = $request->request->getString('environment');
        if (!Uuids::isValid($uuid)) {
            return $request->request->has('environment') ? null : $this->workspace->environmentFor($source);
        }

        $environment = $this->container->get('doctrine')->getRepository(\App\Entity\Environment::class)->findOneBy(['uuid' => $uuid]);

        // One shared with the user, or the collection's default one, which anyone who sees the collection may use.
        return $environment !== null && ($environment->isSharedWith($this->getUser()) || $environment === $source->getSourceGroup()?->getDefaultEnvironment()) ? $environment : null;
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
