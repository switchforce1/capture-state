<?php

namespace App\Controller\Admin;

use App\Builder\ComparisonBuilder;
use App\Entity\Comparison;
use App\Entity\Snapshot;
use App\Entity\SourceGroupComparison;
use App\Factory\ComparisonFactory;
use App\Formatter\SourceGroupSnapshotFormatter;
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

class SourceGroupComparisonCrudController extends AbstractCrudController
{
    public function configureCrud(Crud $crud): Crud
    {
        return $crud->showEntityActionsInlined()
            ->setEntityLabelInSingular('Comparaison de collection')
            ->setEntityLabelInPlural('Comparaisons de collections')
            ->setDefaultSort(['id' => 'DESC']);
    }

    public static function getEntityFqcn(): string
    {
        return SourceGroupComparison::class;
    }

    public function configureFields(string $pageName): iterable
    {
        return [
            TextField::new('reason'),
            TextField::new('code'),
            AssociationField::new('sourceGroupSnapshot1', 'Capture de collection 1')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
            AssociationField::new('sourceGroupSnapshot2', 'Capture de collection 2')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
        ];
    }

    public function configureActions(Actions $actions): Actions
    {
        $createComparisonsAction = Action::new('CreateComparisons', 'Comparer les captures')
            ->setIcon('fa fa-camera')
            ->setTemplatePath('admin/security/capture_action.html.twig')
            ->linkToCrudAction('createComparisons');
        return parent::configureActions($actions)
            ->add(Crud::PAGE_INDEX, $createComparisonsAction)
            ;
    }

    #[AdminRoute('/{id}/create-comparisons', name: 'create_comparisons', options: ['methods' => ['POST']])]
    #[IsCsrfTokenValid('capture_action')]
    public function createComparisons(
        AdminContext                 $adminContext,
        ComparisonBuilder            $comparisonBuilder,
        SourceGroupSnapshotFormatter $sourceGroupSnapshotFormatter,
        ComparisonFactory            $comparisonFactory
    ) {
        $id = $adminContext->getRequest()->attributes->get('id');
        /** @var SourceGroupComparison $sourceGroupComparison */
        $sourceGroupComparison = $this->container->get('doctrine')
            ->getRepository(SourceGroupComparison::class)
            ->find($id) ?? throw $this->createNotFoundException();
        $sourceGroupSnapshot1 = $sourceGroupComparison->getSourceGroupSnapshot1();
        $formattedSourceSnapshots1 = $sourceGroupSnapshotFormatter->getFormattedSourceSnapshots($sourceGroupSnapshot1);
        $sourceGroupSnapshot2 = $sourceGroupComparison->getSourceGroupSnapshot2();
        $formattedSourceSnapshots2 = $sourceGroupSnapshotFormatter->getFormattedSourceSnapshots($sourceGroupSnapshot2);

        $created = 0;
        $failed = 0;
        /**
         * @var int $sourceId
         * @var Snapshot $snapShot1
         */
        foreach ($formattedSourceSnapshots1 as $sourceId => $snapShot1) {
            if (
                !array_key_exists($sourceId, $formattedSourceSnapshots2) ||
                ! $snapShot1 instanceof Snapshot ||
                ! $formattedSourceSnapshots2[$sourceId] instanceof Snapshot
            ) {
                continue;
            }
            $source = $snapShot1->getSource();
            $snapShot2 = $formattedSourceSnapshots2[$sourceId];

            $reason = sprintf(
                '%s : %s => {%s} VS {%s} at %s',
                $sourceGroupComparison->getReason(),
                $source->getLabel(),
                $snapShot1->getCreatedAt()->format('Y-m-d H:i:s'),
                $snapShot2->getCreatedAt()->format('Y-m-d H:i:s'),
                (new \DateTime())->format('Y-m-d H:i:s')
            );
            $comparison = $comparisonFactory->create($snapShot1, $snapShot2);
            $comparison
                ->setSource($source)
                ->setReason($reason);

            try {
                $comparisonBuilder->refreshComparisonData($comparison);
                $this->persistEntity(
                    $this->container->get('doctrine')->getManagerForClass(Comparison::class),
                    $comparison
                );
                ++$created;
            } catch (\JsonException $exception) {
                ++$failed;
            }
        }
        $this->addFlash($failed ? 'warning' : 'success', sprintf(
            'Comparaisons créées : %d. Échecs de traitement JSON : %d.',
            $created,
            $failed
        ));

        // The comparisons list is sorted newest first, so it shows the new ones.
        $url = $this->container->get(AdminUrlGenerator::class)
            ->setController($created > 0 ? ComparisonCrudController::class : SourceGroupComparisonCrudController::class)
            ->setAction(Action::INDEX)
            ->generateUrl();

        return $this->redirect($url);
    }
}
