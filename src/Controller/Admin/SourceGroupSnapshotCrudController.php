<?php

namespace App\Controller\Admin;

use App\Builder\SnapshotBuilder;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\SourceGroupSnapshot;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;

use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class SourceGroupSnapshotCrudController extends AbstractCrudController
{
    public function configureCrud(Crud $crud): Crud
    {
        return $crud->showEntityActionsInlined()
            ->setEntityLabelInSingular('Capture de collection')
            ->setEntityLabelInPlural('Captures de collections');
    }

    public static function getEntityFqcn(): string
    {
        return SourceGroupSnapshot::class;
    }

    public function configureActions(Actions $actions): Actions
    {
        $createSnapshotAction = Action::new('CreateSnapshot', 'Capturer les sources')
            ->setIcon('fa fa-camera')
            ->setTemplatePath('admin/security/capture_action.html.twig')
            ->linkToCrudAction('createSnapshotsAction');
        return parent::configureActions($actions)
            ->add(Crud::PAGE_INDEX, $createSnapshotAction)
            ;
    }

    #[AdminRoute('/{id}/create-snapshots', name: 'create_snapshots', options: ['methods' => ['POST']])]
    #[IsCsrfTokenValid('capture_action')]
    public function createSnapshotsAction(
        AdminContext $adminContext,
        SnapshotBuilder $snapshotBuilder
    ) {
        $id = $adminContext->getRequest()->attributes->get('id');
        /** @var SourceGroupSnapshot $sourceGroupSnapshot */
        $sourceGroupSnapshot = $this->container->get('doctrine')
            ->getRepository(SourceGroupSnapshot::class)
            ->find($id) ?? throw $this->createNotFoundException();
        $existingSnapshots =  $sourceGroupSnapshot->getSnapshots();
        if (!$existingSnapshots->isEmpty()) {
            $this->addFlash(
                'warning',
                'Cette capture de collection contient déjà des captures de sources. Créez une nouvelle capture de collection.'
            );
        } else {
            $sourceGroup = $sourceGroupSnapshot->getSourceGroup();
            $sources = $sourceGroup->getSources();
            /** @var Source $source */
            foreach ($sources as $source) {
                /** @var Snapshot $snapshot */
                $snapshot = $snapshotBuilder->buildSnapshot($source);
                if (!empty($snapshot)) {
                    $snapshot->setSourceGroupSnapshot($sourceGroupSnapshot);
                    $this->persistEntity(
                        $this->container->get('doctrine')->getManagerForClass($adminContext->getEntity()->getFqcn()),
                        $snapshot
                    );
                }
            }
            $this->addFlash('success', 'Snapshot created');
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
                TextField::new('name'),
                TextField::new('code'),
                AssociationField::new('sourceGroup', 'Collection de sources')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
                AssociationField::new('snapshots'),
            ];
        }
        return [
            TextField::new('name'),
            TextField::new('code'),
            AssociationField::new('sourceGroup', 'Collection de sources')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
        ];
    }
}
