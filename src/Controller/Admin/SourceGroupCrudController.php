<?php

namespace App\Controller\Admin;

use App\Builder\CollectionRemover;
use App\Organization\CollectionAccess;
use App\Entity\Environment;
use App\Entity\Organization;
use App\Organization\OrganizationRoles;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use App\Entity\Source;
use App\Entity\SourceFolder;
use App\Entity\SourceGroup;
use App\Folder\SourceFolders;
use App\Import\CollectionImporter;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use App\Environment\EnvironmentComparison;
use App\Translation\UserRuntimeException;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatableInterface;
use App\Entity\User;
use App\Identifier\Uuids;
use App\Repository\OrganizationRepository;
use App\Translation\TranslatesMessages;
use App\Workspace\Workspace;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextEditorField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

use function Symfony\Component\Translation\t;

class SourceGroupCrudController extends AbstractCrudController
{
    use InlineFilters;
    use TranslatesMessages;
    use EditorActions;

    public function __construct(
        private readonly Workspace $workspace,
        private readonly OrganizationRoles $roles,
        private readonly CollectionRemover $remover,
    ) {
    }

  public function configureCrud(Crud $crud): Crud
  {
    return $crud
      ->setEntityLabelInSingular('entity.source_group.singular')
      ->setEntityLabelInPlural('entity.source_group.plural');
  }

    public function createEntity(string $entityFqcn): SourceGroup
    {
        /** @var User $user */
        $user = $this->getUser();
        $entity = new SourceGroup();
        $entity->setOwner($user);
        // Proposed by the form, which may change it.
        $entity->shareWith($this->proposedOrganization());

        return $entity;
    }

    public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        parent::persistEntity($entityManager, $entityInstance);
        $this->warnOutsideWorkspace($entityInstance);
    }

    /** A new collection the current organization does not hold is missing from the list the user goes back to. */
    private function warnOutsideWorkspace(SourceGroup $group): void
    {
        $organization = $this->workspace->organization();
        if ($organization !== null && $group->getOrganization() !== $organization) {
            $this->flash('info', 'workspace.flash.collection_outside', ['name' => (string) $group->getName(), 'organization' => $organization->getName()]);
        }
    }

    /** @return array<string, Organization> by UUID, those the user may share a collection with: as PermissionEditor, the ones they manage */
    private function shareableOrganizations(): array
    {
        /** @var User $user */
        $user = $this->getUser();
        $organizations = [];
        foreach ($this->workspace->organizations() as $organization) {
            if ($this->roles->manages($user, $organization)) {
                $organizations[$organization->getUuid()] = $organization;
            }
        }

        return $organizations;
    }

    private function proposedOrganization(): ?Organization
    {
        return $this->shareableOrganizations()[$this->workspace->organization()?->getUuid() ?? ''] ?? null;
    }

    public static function getEntityFqcn(): string
    {
        return SourceGroup::class;
    }

    public function configureActions(Actions $actions): Actions
    {
        $sources = Action::new('groupSources', 'action.view_sources')
            ->setIcon('fa fa-dot-circle')
            ->linkToRoute('admin_source_index', static fn (SourceGroup $group): array => RelatedListLink::filter('sourceGroup', $group->getUuid()));
        $captures = Action::new('groupSnapshots', 'action.view_snapshots')
            ->setIcon('fa fa-layer-group')
            ->linkToRoute('admin_source_group_snapshot_index', static fn (SourceGroup $group): array => RelatedListLink::filter('sourceGroup', $group->getUuid()));

        $compareEnvironments = Action::new('compareEnvironments', 'environment.action.compare')
            ->setIcon('fa fa-code-compare')
            ->linkToRoute('admin_source_group_compare_environments', static fn (SourceGroup $group): array => ['id' => $group->getUuid()]);

        // A collection from an OpenAPI document or a Postman collection, see CollectionImporter.
        $import = Action::new('importCollection', 'import.action')
            ->setIcon('fa fa-file-import')
            ->linkToRoute('admin_source_group_import')
            ->createAsGlobalAction();

        $actions = $this->forEditorsOnly(parent::configureActions($actions)
            ->add(Crud::PAGE_INDEX, $import)
            ->add(Crud::PAGE_INDEX, $this->permissionsAction('collection'))
            ->add(Crud::PAGE_DETAIL, $this->permissionsAction('collection'))
            ->add(Crud::PAGE_DETAIL, $sources)
            ->add(Crud::PAGE_DETAIL, $captures)
            ->add(Crud::PAGE_DETAIL, $compareEnvironments)
            ->add(Crud::PAGE_INDEX, $sources)
            ->add(Crud::PAGE_INDEX, $captures), ['compareEnvironments']);
        if (!$this->deletesAnyCollection()) {
            return $actions;
        }
        // An application administrator deletes any collection, with all it holds: one at a time, told what goes.
        $confirm = static fn (Action $action): Action => $action
            ->displayIf(static fn (): bool => true)
            ->askConfirmation(static fn (SourceGroup $group): TranslatableInterface => t('source_group.delete_all_confirm', [
                'name' => (string) $group->getName(),
                'owner' => $group->getOwner()?->getUserIdentifier() ?? '—',
                'count' => $group->getSources()->count(),
            ]));

        return $actions
            ->disable(Action::BATCH_DELETE)
            ->update(Crud::PAGE_INDEX, Action::DELETE, $confirm)
            ->update(Crud::PAGE_DETAIL, Action::DELETE, $confirm);
    }

    /** Anyone else deletes an empty collection they edit, as ReadOnlyGuard and the foreign keys require. */
    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        if ($this->deletesAnyCollection() && $entityInstance instanceof SourceGroup) {
            $this->remover->remove($entityInstance);

            return;
        }
        parent::deleteEntity($entityManager, $entityInstance);
    }

    private function deletesAnyCollection(): bool
    {
        $user = $this->getUser();

        return $user instanceof User && $user->isAdministrator();
    }

    /**
     * Creates a collection from an OpenAPI 3 document or a Postman collection v2.1,
     * sent as a file or pasted: its folders, its sources and its default
     * environment, see App\Import\CollectionImporter.
     */
    #[AdminRoute('/import', name: 'import', options: ['methods' => ['GET', 'POST']])]
    public function importCollection(Request $request, CollectionImporter $importer): Response
    {
        $values = [
            'name' => trim($request->request->getString('name')),
            'base_url' => trim($request->request->getString('base_url')),
            'unsafe' => $request->request->getBoolean('unsafe'),
            'organization' => $request->request->getString('organization', (string) $this->proposedOrganization()?->getUuid()),
        ];
        $organizations = $this->shareableOrganizations();
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('import_collection', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $content = $this->importedContent($request);
                if ($values['base_url'] !== '' && (filter_var($values['base_url'], FILTER_VALIDATE_URL) === false || preg_match('~^https?://~i', $values['base_url']) !== 1)) {
                    throw new UserRuntimeException('import.error.base_url_invalid');
                }
                $imported = $importer->read($content, $values['unsafe'], $values['base_url'] ?: null);
                /** @var User $user */
                $user = $this->getUser();
                $group = $importer->create($imported, $user, $values['name'], $organizations[$values['organization']] ?? null);
                $this->warnOutsideWorkspace($group);
                $this->flash($imported->skipped > 0 ? 'warning' : 'success', 'import.flash.imported', [
                    'format' => $imported->format === 'openapi' ? 'OpenAPI' : 'Postman',
                    'count' => $group->getSources()->count(),
                    'skipped' => $imported->skipped,
                ]);
                if ($group->getDefaultEnvironment() !== null) {
                    $this->flash('info', 'import.flash.environment', ['name' => (string) $group->getDefaultEnvironment()->getName()]);
                }

                return $this->redirect($this->container->get(AdminUrlGenerator::class)
                    ->setController(self::class)
                    ->setAction(Action::DETAIL)
                    ->setEntityId($group->getUuid())
                    ->generateUrl());
            } catch (UserRuntimeException $exception) {
                $error = $this->errorMessage($exception);
            }
        }

        return $this->render('admin/source_group/import.html.twig', [
            'values' => $values,
            'organizations' => $organizations,
            'error' => $error,
            'max_megabytes' => CollectionImporter::MAX_BYTES / 1_000_000,
            'max_sources' => CollectionImporter::MAX_SOURCES,
        ], new Response(status: $error === null ? 200 : 422));
    }

    /** The uploaded file, else the pasted text. */
    private function importedContent(Request $request): string
    {
        $file = $request->files->get('file');
        if ($file instanceof UploadedFile) {
            if (!$file->isValid() || $file->getSize() > CollectionImporter::MAX_BYTES) {
                throw new UserRuntimeException('import.error.too_large', ['max' => CollectionImporter::MAX_BYTES / 1_000_000]);
            }

            return (string) file_get_contents($file->getPathname());
        }
        $content = $request->request->getString('content');
        if (trim($content) === '') {
            throw new UserRuntimeException('import.error.no_file');
        }

        return $content;
    }

    /**
     * "Staging against prod" in one click: the collection captured in both
     * environments, then compared source by source, see EnvironmentComparison.
     */
    #[AdminRoute('/{id}/compare-environments', name: 'compare_environments', options: ['methods' => ['GET', 'POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
    public function compareEnvironments(Request $request, string $id, EnvironmentComparison $comparison, CollectionAccess $access): Response
    {
        $doctrine = $this->container->get('doctrine');
        // Queries, unlike find(), always go through the capture_access filter.
        $group = $doctrine->getRepository(SourceGroup::class)->findOneBy(['uuid' => $id]) ?? throw $this->createNotFoundException();
        // Any environment the user sees, theirs or shared with them, see EnvironmentRepository.
        $environments = $doctrine->getRepository(Environment::class)->visible($this->getUser());
        // Its default one first, which anyone who sees the collection may capture with.
        $default = $group->getDefaultEnvironment();
        if ($default !== null) {
            $environments = [$default, ...array_filter($environments, static fn (Environment $environment): bool => $environment !== $default)];
        }
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('compare_environments_'.$group->getId(), $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $access->denyUnlessActionable($group);
            $pick = static fn (string $field): ?Environment => array_values(array_filter($environments, static fn (Environment $environment): bool => $environment->getUuid() === $request->request->getString($field)))[0] ?? null;
            $first = $pick('first');
            $second = $pick('second');
            if ($first === null || $second === null) {
                throw $this->createNotFoundException();
            }
            try {
                ['comparison' => $result, 'compared' => $compared, 'failed' => $failed, 'errors' => $errors] = $comparison->compare($group, $first, $second, (string) $group->getName());
            } catch (UserRuntimeException $exception) {
                $this->addFlash('danger', $this->errorMessage($exception));

                return $this->redirectToRoute('admin_source_group_compare_environments', ['id' => $id]);
            }
            foreach (array_slice($errors, 0, 5) as $error) {
                $this->addFlash('warning', $error);
            }
            if ($result === null) {
                $this->flash('danger', 'environment.flash.not_captured');

                return $this->redirectToRoute('admin_source_group_compare_environments', ['id' => $id]);
            }
            $this->flash($failed > 0 ? 'warning' : 'success', 'environment.flash.compared', [
                'first' => (string) $first->getName(), 'second' => (string) $second->getName(), 'created' => $compared, 'failed' => $failed,
            ]);

            return $this->redirect($this->container->get(AdminUrlGenerator::class)
                ->setController(SourceGroupComparisonCrudController::class)
                ->setAction(Action::DETAIL)
                ->setEntityId($result->getUuid())
                ->generateUrl());
        }

        // The default one as reference, the next one compared.
        return $this->render('admin/environment/compare.html.twig', [
            'group' => $group,
            'environments' => $environments,
            'selected' => ['first' => $environments[0] ?? null, 'second' => $environments[1] ?? null],
        ]);
    }

    #[AdminRoute('/{id}/folders', name: 'folder_create', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
    public function createFolder(Request $request, string $id, SourceFolders $folders): Response
    {
        $group = $this->folderGroup($request, $id);

        return $this->changeFolders($group, function () use ($request, $group, $folders): ?SourceFolder {
            return $folders->create($group, $request->request->getString('name'), $this->requestedFolder($group, $request->request->getString('parent')));
        }, 'folder.flash.created');
    }

    #[AdminRoute('/{id}/folders/{folder}/update', name: 'folder_update', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN, 'folder' => Uuids::PATTERN]])]
    public function updateFolder(Request $request, string $id, string $folder, SourceFolders $folders): Response
    {
        $group = $this->folderGroup($request, $id);
        $updated = $this->requestedFolder($group, $folder) ?? throw $this->createNotFoundException();

        return $this->changeFolders($group, function () use ($request, $group, $folders, $updated): SourceFolder {
            $folders->update($updated, $request->request->getString('name'), $this->requestedFolder($group, $request->request->getString('parent')));

            return $updated;
        }, 'folder.flash.updated');
    }

    #[AdminRoute('/{id}/folders/{folder}/delete', name: 'folder_delete', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN, 'folder' => Uuids::PATTERN]])]
    public function deleteFolder(Request $request, string $id, string $folder, SourceFolders $folders): Response
    {
        $group = $this->folderGroup($request, $id);
        $deleted = $this->requestedFolder($group, $folder) ?? throw $this->createNotFoundException();
        $parent = $deleted->getParent();

        return $this->changeFolders($group, static function () use ($folders, $deleted, $parent): ?SourceFolder {
            $folders->delete($deleted);

            return $parent;
        }, 'folder.flash.deleted', ['name' => $deleted->getName()]);
    }

    #[AdminRoute('/{id}/sources/{source}/move', name: 'source_move', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN, 'source' => Uuids::PATTERN]])]
    public function moveSource(Request $request, string $id, string $source, SourceFolders $folders): Response
    {
        $group = $this->folderGroup($request, $id);
        $moved = $this->container->get('doctrine')->getRepository(Source::class)->findOneBy(['uuid' => $source, 'sourceGroup' => $group])
            ?? throw $this->createNotFoundException();

        return $this->changeFolders($group, function () use ($request, $group, $folders, $moved): ?SourceFolder {
            $folder = $this->requestedFolder($group, $request->request->getString('folder'));
            $folders->moveSource($moved, $folder);

            return $folder;
        }, 'folder.flash.source_moved', ['name' => (string) $moved->getLabel()]);
    }

    /** The collection, through the capture_access filter, after the form's token. */
    private function folderGroup(Request $request, string $id): SourceGroup
    {
        if (!$this->isCsrfTokenValid('source_folders_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        return $this->container->get('doctrine')->getRepository(SourceGroup::class)->findOneBy(['uuid' => $id])
            ?? throw $this->createNotFoundException();
    }

    /** A folder of this collection, or null for an empty value (its root). */
    private function requestedFolder(SourceGroup $group, string $id): ?SourceFolder
    {
        if ($id === '') {
            return null;
        }

        return $this->container->get('doctrine')->getRepository(SourceFolder::class)->findOneBy(['uuid' => Uuids::valid($id), 'sourceGroup' => $group])
            ?? throw $this->createNotFoundException();
    }

    /**
     * Runs the change, then goes back to the collection, on the folder it returns.
     *
     * @param callable(): ?SourceFolder $change
     * @param array<string, mixed>      $parameters
     */
    private function changeFolders(SourceGroup $group, callable $change, string $success, array $parameters = []): Response
    {
        $folder = null;
        try {
            $folder = $change();
            $this->flash('success', $success, $parameters + ['name' => (string) $folder?->getName()]);
        } catch (UserRuntimeException $exception) {
            $this->addFlash('danger', $this->errorMessage($exception));
        }

        return $this->redirect($this->container->get(AdminUrlGenerator::class)
            ->setController(self::class)
            ->setAction(Action::DETAIL)
            ->setEntityId($group->getUuid())
            ->set('folder', $folder?->getUuid())
            ->generateUrl().($folder === null ? '#folders' : '#folder-'.$folder->getUuid()));
    }

    /**
     * Labels of a list, where two organizations may be named alike.
     *
     * @param array<string, Organization> $organizations
     *
     * @return list<string>
     */
    private static function names(array $organizations): array
    {
        $names = array_map(static fn (Organization $organization): string => $organization->getName(), $organizations);
        $counts = array_count_values($names);

        return array_values(array_map(static fn (string $name, Organization $organization): string => $counts[$name] > 1 ? "$name (#{$organization->getId()})" : $name, $names, $organizations));
    }

    private function retentionField(): IntegerField
    {
        return IntegerField::new('retentionDays', 'field.retention_days')
            ->formatValue(fn (?int $days): string => $days === null
                ? $this->trans('field.retention_forever')
                : $this->trans('field.retention_value', ['days' => $days]));
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(TextFilter::new('name', 'field.name'))
            ->add(EntityFilter::new('organization', 'field.organization')
                ->setFormTypeOption('value_type_options.choice_label', 'name')
                ->setFormTypeOption('value_type_options.query_builder', function (OrganizationRepository $organizations): QueryBuilder {
                    /** @var User $user */
                    $user = $this->getUser();

                    return $organizations
                        ->offeredTo($organizations->createQueryBuilder('organization'), $user)
                        ->orderBy('organization.name');
                }))
            ->add(DateTimeFilter::new('createdAt', 'field.created_at'));
    }

    public function configureFields(string $pageName): iterable
    {
        if ($pageName === Crud::PAGE_INDEX) {
            return [
                TextField::new('name', 'field.name'),
                TextField::new('description', 'field.description')->formatValue(
                    static fn (?string $value): ?string => $value === null ? null : html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                ),
                $this->permissionsField(),
                $this->retentionField(),
                AssociationField::new('defaultEnvironment', 'field.default_environment')->setSortable(false),
                TextareaField::new('comparisonRulesText', 'field.comparison_rules')
                    ->setTemplatePath('admin/field/comparison_rules.html.twig'),
                DateTimeField::new('createdAt', 'field.created_at'),
                DateTimeField::new('updatedAt', 'field.updated_at'),
                AssociationField::new('sources', 'field.sources'),
            ];
        }
        if ($pageName === Crud::PAGE_DETAIL) {
            // Short values first, on as few rows as possible; then the long ones, when filled in.
            $group = $this->getContext()?->getEntity()->getInstance();
            $fields = [
                TextField::new('name', 'field.name'),
                $this->permissionsField(),
                $this->retentionField(),
                AssociationField::new('defaultEnvironment', 'field.default_environment'),
                DateTimeField::new('createdAt', 'field.created_at'),
                DateTimeField::new('updatedAt', 'field.updated_at'),
                TextareaField::new('comparisonRulesText', 'field.comparison_rules')
                    ->setTemplatePath('admin/field/comparison_rules.html.twig'),
            ];
            if (!$group instanceof SourceGroup || trim(strip_tags((string) $group->getDescription())) !== '') {
                $fields[] = TextEditorField::new('description', 'field.description')->setTemplatePath('admin/field/source_group_description.html.twig');
            }

            return [
                ...$fields,
                // Its folders and sources as a tree, in their own section, see SourceFolder.
                FormField::addFieldset('folder.section', 'fa fa-folder-tree'),
                Field::new('rootFolders', false)
                    ->setSortable(false)
                    ->addCssClass('cs-detail-wide')
                    ->setTemplatePath('admin/source_group/_folders.html.twig'),
            ];
        }
        $organizations = $pageName === Crud::PAGE_NEW ? $this->shareableOrganizations() : [];

        return [
            TextField::new('name', 'field.name'),
            // Afterwards, on the page of its permissions.
            ...($organizations === [] ? [] : [ChoiceField::new('organization', 'field.organization')
                ->setChoices(static fn (): array => array_map(static fn (Organization $organization): string => $organization->getUuid(), array_combine(self::names($organizations), $organizations)))
                ->setRequired(false)
                ->setHelp('workspace.collection_help')
                ->setFormTypeOptions([
                    'placeholder' => 'workspace.collection_private',
                    'getter' => static fn (SourceGroup $group): ?string => $group->getOrganization()?->getUuid(),
                    'setter' => static function (SourceGroup $group, ?string $uuid) use ($organizations): void {
                        $group->shareWith($organizations[$uuid ?? ''] ?? null);
                    },
                ])]),
            TextEditorField::new('description', 'field.description')
                ->setRequired(false)
                ->setFormTypeOption('sanitize_html', true),
            IntegerField::new('retentionDays', 'field.retention_days')
                ->setRequired(false)
                ->setHelp('field.retention_days_help')
                ->setFormTypeOption('attr', ['min' => 1, 'max' => SourceGroup::MAX_RETENTION_DAYS, 'placeholder' => 30]),
            // Those shared with the user, plus the one already chosen; none sends the sources as they are.
            AssociationField::new('defaultEnvironment', 'field.default_environment')
                ->setQueryBuilder(fn (QueryBuilder $queryBuilder): QueryBuilder => $this->container->get('doctrine')->getRepository(Environment::class)
                    ->offeredTo($queryBuilder, $this->getUser(), $this->getContext()?->getEntity()->getInstance()?->getDefaultEnvironment()))
                ->setRequired(false)
                ->setHelp('field.default_environment_help'),
            // Shared by every source of the collection, see App\Comparison\ComparisonRules.
            TextareaField::new('comparisonRulesText', 'field.comparison_rules')
                ->setRequired(false)
                ->setNumOfRows(5)
                ->setHelp('field.comparison_rules_group_help')
                ->setFormTypeOption('attr', ['placeholder' => "ignore data.meta.generatedAt\nnumber items[*].price 1%\ndate **.updatedAt 5m\nunordered items id", 'spellcheck' => 'false', 'class' => 'font-monospace']),
        ];
    }
}
