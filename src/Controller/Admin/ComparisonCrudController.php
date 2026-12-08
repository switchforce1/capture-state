<?php
declare(strict_types=1);

namespace App\Controller\Admin;

use App\Builder\ComparisonBuilder;
use App\Ai\AiProvider;
use App\Ai\AiComparison;
use App\Ai\ConnectorVault;
use App\Entity\User;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\HttpFoundation\Response;
use App\Entity\Comparison;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;

use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class ComparisonCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return Comparison::class;
    }

    public function configureFields(string $pageName): iterable
    {
        if (Crud::PAGE_DETAIL === $pageName) {
            return [
                TextField::new('reason'),
                AssociationField::new('source')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
                AssociationField::new('snapshot1')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
                AssociationField::new('snapshot2')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
                DateTimeField::new('createdAt'),
                DateTimeField::new('updatedAt'),
                TextareaField::new('mainData', 'Snapshot 1 -> Snapshot 2')
                    ->addCssClass('compare-main-data'),
                TextareaField::new('revertData', 'Snapshot 2 -> Snapshot 1')
                    ->addCssClass('compare-revert-data')
            ];
        }

        return [
            TextField::new('reason'),
            AssociationField::new('source')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
            AssociationField::new('snapshot1')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
            AssociationField::new('snapshot2')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
            DateTimeField::new('createdAt'),
            DateTimeField::new('updatedAt'),
        ];
    }

    public function configureActions(Actions $actions): Actions
    {
        $refreshDataAction = Action::new('RefreshData', 'Refresh compare data')
            ->setIcon('fa fa-cycle')
            ->setTemplatePath('admin/security/capture_action.html.twig')
            ->linkToCrudAction('refreshDataAction')
        ;
//        $deleteSelectedItemsAction = Action::new('deleteSelectedItemsAction', 'Delete selected items')
//            ->setIcon('fa fa-trash')
//            ->linkToCrudAction('deleteSelected')
//        ;

        return parent::configureActions($actions)
            ->add(Crud::PAGE_DETAIL, $refreshDataAction)
            ->add(Crud::PAGE_DETAIL, Action::new('aiComparison', 'Comparer avec une IA')
                ->setIcon('fa fa-robot')->linkToCrudAction('aiComparison'))
//            ->addBatchAction($deleteSelectedItemsAction)
        ;
    }

    #[AdminRoute('/{id}/ai', name: 'ai', options: ['methods' => ['GET', 'POST']])]
    public function aiComparison(AdminContext $context, #[CurrentUser] User $user, AiComparison $ai, ConnectorVault $vault, ComparisonBuilder $builder): Response
    {
        $comparison = $context->getEntity()->getInstance();
        if (!$comparison instanceof Comparison) {
            throw $this->createNotFoundException();
        }
        $choices = [];
        foreach ($user->connectors() as $name => $item) {
            if ($item['enabled']) {
                $choices[$name] = ['label' => AiProvider::from($name)->label(), 'default' => $item['default'], 'model' => $item['model']];
            }
        }
        $request = $context->getRequest();
        $result = $error = $selected = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('ai_compare_'.$comparison->getId(), $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $selected = $request->request->getString('provider');
            if (!isset($choices[$selected])) {
                throw $this->createAccessDeniedException('Connecteur indisponible.');
            }
            try {
                $copy = clone $comparison;
                $diff = $builder->refreshComparisonData($copy)->getMainData();
                $item = $user->connectors()[$selected];
                $result = $ai->explain(AiProvider::from($selected), $item['model'], $vault->open($item['key']), $diff);
            } catch (\JsonException) {
                $error = 'Les données JSON de cette comparaison sont illisibles.';
            } catch (\DomainException|\RuntimeException $exception) {
                $error = $exception->getMessage();
            }
        }
        return $this->render('admin/ai/compare.html.twig', [
            'comparison' => $comparison, 'choices' => $choices, 'result' => $result, 'error' => $error, 'selected' => $selected,
        ])->setPrivate()->setMaxAge(0);
    }

    #[AdminRoute('/{id}/refresh-data', name: 'refresh_data', options: ['methods' => ['POST']])]
    #[IsCsrfTokenValid('capture_action')]
    public function refreshDataAction(AdminContext $adminContext, ComparisonBuilder $comparisonBuilder)
    {
        $id = $adminContext->getRequest()->attributes->get('id')
            ?? $adminContext->getRequest()->query->get('entityId');
        /** @var Comparison $comparison */
        $comparison = $this->container->get('doctrine')
            ->getRepository(Comparison::class)
            ->find($id) ?? throw $this->createNotFoundException();
        try {
            $comparisonBuilder->refreshComparisonData($comparison);
            $this->persistEntity($this->container->get('doctrine')->getManagerForClass($adminContext->getEntity()->getFqcn()), $comparison);
            $this->addFlash('success', 'Comparison data successfully refreshed.');
        } catch (\JsonException $exception) {
            $this->addFlash('warning', 'Comparaison impossible : les données JSON ne peuvent pas être traitées.');
        }

        $url = $this->container->get(AdminUrlGenerator::class)
            ->setController(ComparisonCrudController::class)
            ->setAction(Action::DETAIL)
            ->setEntityId($comparison->getId())
            ->generateUrl();

        return $this->redirect($url);
    }

//    public function deleteSelectedItemsAction(AdminContext $context, BatchActionDto $batchActionDto)
//    {
//        $event = new BeforeCrudActionEvent($context);
//        $this->container->get('event_dispatcher')->dispatch($event);
//        if ($event->isPropagationStopped()) {
//            return $event->getResponse();
//        }
//
//        if (!$this->isCsrfTokenValid('ea-batch-action-'.Action::BATCH_DELETE, $batchActionDto->getCsrfToken())) {
//            return $this->redirectToRoute($context->getDashboardRouteName());
//        }
//
//        $ids = $batchActionDto->getEntityIds();
//
//    }

    public function configureAssets(Assets $assets): Assets
    {
        return parent::configureAssets($assets)
            ->addWebpackEncoreEntry('admin_compare');
    }
}
