<?php

namespace App\Controller\Admin;

use App\Builder\SourceGroupComparisonBuilder;
use App\Entity\Comparison;
use App\Entity\SourceGroupComparison;
use App\Translation\TranslatesMessages;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;

use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class SourceGroupComparisonCrudController extends AbstractCrudController
{
    use InlineFilters;
    use TranslatesMessages;

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->showEntityActionsInlined()
            ->setEntityLabelInSingular('entity.group_comparison.singular')
            ->setEntityLabelInPlural('entity.group_comparison.plural')
            ->setDefaultSort(['id' => 'DESC']);
    }

    public static function getEntityFqcn(): string
    {
        return SourceGroupComparison::class;
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(TextFilter::new('code', 'field.code'))
            ->add(TextFilter::new('reason', 'field.reason'));
    }

    public function configureFields(string $pageName): iterable
    {
        return [
            TextField::new('reason', 'field.reason'),
            TextField::new('code', 'field.code'),
            AssociationField::new('sourceGroupSnapshot1', 'field.group_snapshot1')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
            AssociationField::new('sourceGroupSnapshot2', 'field.group_snapshot2')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
        ];
    }

    public function configureActions(Actions $actions): Actions
    {
        $createComparisonsAction = Action::new('CreateComparisons', 'action.compare_snapshots')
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
        SourceGroupComparisonBuilder $sourceGroupComparisonBuilder,
    ) {
        $id = $adminContext->getRequest()->attributes->get('id');
        /** @var SourceGroupComparison $sourceGroupComparison */
        $sourceGroupComparison = $this->container->get('doctrine')
            ->getRepository(SourceGroupComparison::class)
            ->find($id) ?? throw $this->createNotFoundException();

        ['comparisons' => $comparisons, 'failed' => $failed] = $sourceGroupComparisonBuilder->buildComparisons($sourceGroupComparison);
        $entityManager = $this->container->get('doctrine')->getManagerForClass(Comparison::class);
        foreach ($comparisons as $comparison) {
            $this->persistEntity($entityManager, $comparison);
        }
        $created = count($comparisons);
        $this->flash($failed ? 'warning' : 'success', 'flash.comparisons_created', ['created' => $created, 'failed' => $failed]);

        // The comparisons list is sorted newest first, so it shows the new ones.
        $url = $this->container->get(AdminUrlGenerator::class)
            ->setController($created > 0 ? ComparisonCrudController::class : SourceGroupComparisonCrudController::class)
            ->setAction(Action::INDEX)
            ->generateUrl();

        return $this->redirect($url);
    }
}
