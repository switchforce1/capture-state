<?php

namespace App\Controller\Admin;

use App\Organization\CollectionAccess;
use App\Builder\SourceGroupCaptureBuilder;
use App\Entity\SourceGroupSnapshot;
use App\Translation\TranslatesMessages;
use App\Workspace\Workspace;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;

use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class SourceGroupSnapshotCrudController extends AbstractCrudController
{
    use InlineFilters;
    use TranslatesMessages;

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->showEntityActionsInlined()
            ->setEntityLabelInSingular('entity.group_snapshot.singular')
            ->setEntityLabelInPlural('entity.group_snapshot.plural')
            ->setDefaultSort(['id' => 'DESC']);
    }

    public function __construct(private readonly Workspace $workspace)
    {
    }

    /** In the current environment at first. */
    public function createEntity(string $entityFqcn): SourceGroupSnapshot
    {
        return (new SourceGroupSnapshot())->setEnvironment($this->workspace->isElsewhere() ? null : $this->workspace->environment());
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(TextFilter::new('name', 'field.name'))
            ->add(TextFilter::new('code', 'field.code'))
            ->add(EntityFilter::new('sourceGroup', 'field.source_group'));
    }

    public static function getEntityFqcn(): string
    {
        return SourceGroupSnapshot::class;
    }

    public function configureActions(Actions $actions): Actions
    {
        $createSnapshotAction = Action::new('CreateSnapshot', 'action.capture_sources')
            ->setIcon('fa fa-camera')
            ->setTemplatePath('admin/security/capture_action.html.twig')
            ->linkToCrudAction('createSnapshotsAction');
        $snapshotsAction = Action::new('groupSnapshotSnapshots', 'action.view_snapshots')
            ->setIcon('fa fa-camera')
            ->linkToRoute('admin_snapshot_index', static fn (SourceGroupSnapshot $groupSnapshot): array => RelatedListLink::filter('sourceGroupSnapshot', $groupSnapshot->getUuid()));

        return parent::configureActions($actions)
            ->add(Crud::PAGE_INDEX, $createSnapshotAction)
            ->add(Crud::PAGE_INDEX, $snapshotsAction)
            ->add(Crud::PAGE_DETAIL, $snapshotsAction)
            ;
    }

    #[AdminRoute('/{id}/create-snapshots', name: 'create_snapshots', options: ['methods' => ['POST']])]
    #[IsCsrfTokenValid('capture_action')]
    public function createSnapshotsAction(
        AdminContext $adminContext,
        SourceGroupCaptureBuilder $captureBuilder,
        CollectionAccess $access,
    ) {
        $id = $adminContext->getRequest()->attributes->get('id');
        /** @var SourceGroupSnapshot $sourceGroupSnapshot */
        $sourceGroupSnapshot = $this->container->get('doctrine')
            ->getRepository(SourceGroupSnapshot::class)
            ->find($id) ?? throw $this->createNotFoundException();
        $access->denyUnlessActionable($sourceGroupSnapshot);
        $existingSnapshots =  $sourceGroupSnapshot->getSnapshots();
        if (!$existingSnapshots->isEmpty()) {
            $this->flash('warning', 'flash.group_snapshot_not_empty');
        } else {
            // A source that fails (invalid URL, missing variable, network) is skipped and reported.
            ['snapshots' => $snapshots, 'errors' => $errors] = $captureBuilder->capture($sourceGroupSnapshot);
            $manager = $this->container->get('doctrine')->getManagerForClass($adminContext->getEntity()->getFqcn());
            foreach ($snapshots as $snapshot) {
                $manager->persist($snapshot);
            }
            $manager->flush();
            foreach (array_slice($errors, 0, 5) as $error) {
                $this->addFlash('warning', $error);
            }
            if ($errors === []) {
                $this->flash('success', 'flash.group_snapshots_created');
            } else {
                $this->flash($snapshots === [] ? 'danger' : 'warning', 'flash.group_snapshots_partial', ['created' => count($snapshots), 'failed' => count($errors)]);
            }

            // Show the captures that were just created.
            return $this->redirectToRoute('admin_snapshot_index', RelatedListLink::filter('sourceGroupSnapshot', $sourceGroupSnapshot->getUuid()));
        }

        $url = $this->container->get(AdminUrlGenerator::class)
            ->setController(SourceGroupSnapshotCrudController::class)
            ->setAction(Action::INDEX)
            ->generateUrl();

        return $this->redirect($url);
    }

    public function configureFields(string $pageName): iterable
    {
        if (in_array($pageName, [Crud::PAGE_DETAIL, Crud::PAGE_INDEX])) {
            return [
                TextField::new('name', 'field.name'),
                TextField::new('code', 'field.code'),
                AssociationField::new('sourceGroup', 'field.source_group')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
                TextField::new('environmentName', 'environment.entity.singular'),
                AssociationField::new('snapshots', 'field.snapshots'),
            ];
        }
        return [
            TextField::new('name', 'field.name'),
            TextField::new('code', 'field.code'),
            AssociationField::new('sourceGroup', 'field.source_group')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
            // One shared with the user; the collection's default one otherwise.
            AssociationField::new('environment', 'environment.entity.singular')
                ->setQueryBuilder(fn (\Doctrine\ORM\QueryBuilder $queryBuilder): \Doctrine\ORM\QueryBuilder => $this->container->get('doctrine')->getRepository(\App\Entity\Environment::class)
                    ->offeredTo($queryBuilder, $this->getUser(), $this->getContext()?->getEntity()->getInstance()?->getEnvironment()))
                ->setRequired(false)
                ->setHelp('environment.capture_help')
                ->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
        ];
    }
}
