<?php
declare(strict_types=1);

namespace App\Controller\Admin;

use App\Builder\ComparisonBuilder;
use App\Ai\AiProvider;
use App\Repository\AiConnectorRepository;
use App\Repository\AiComparisonReportRepository;
use App\Ai\AiComparison;
use App\Ai\ConnectorVault;
use App\Entity\User;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\HttpFoundation\Response;
use App\Entity\Comparison;
use App\Translation\TranslatesMessages;
use App\Translation\UserMessageException;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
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
    use TranslatesMessages;

    public static function getEntityFqcn(): string
    {
        return Comparison::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.comparison.singular')
            ->setEntityLabelInPlural('entity.comparison.plural')
            ->setDefaultSort(['createdAt' => 'DESC']);
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('source', 'field.source'))
            ->add(DateTimeFilter::new('createdAt', 'field.created_at'));
    }

    public function configureFields(string $pageName): iterable
    {
        if (Crud::PAGE_DETAIL === $pageName) {
            return [
                TextField::new('reason', 'field.reason'),
                AssociationField::new('source', 'field.source')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
                AssociationField::new('snapshot1', 'field.snapshot1')
                    ->setTemplatePath('admin/comparison/snapshot_preview.html.twig'),
                AssociationField::new('snapshot2', 'field.snapshot2')
                    ->setTemplatePath('admin/comparison/snapshot_preview.html.twig'),
                DateTimeField::new('createdAt', 'field.created_at'),
                DateTimeField::new('updatedAt', 'field.updated_at'),
                TextareaField::new('mainData', 'field.main_data')
                    ->addCssClass('compare-main-data'),
                TextareaField::new('revertData', 'field.revert_data')
                    ->addCssClass('compare-revert-data')
            ];
        }

        return [
            TextField::new('reason', 'field.reason'),
            AssociationField::new('source', 'field.source')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
            AssociationField::new('snapshot1', 'field.snapshot1')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
            AssociationField::new('snapshot2', 'field.snapshot2')->setFormTypeOption('disabled', $pageName === Crud::PAGE_EDIT),
            DateTimeField::new('createdAt', 'field.created_at'),
            DateTimeField::new('updatedAt', 'field.updated_at'),
        ];
    }

    public function configureActions(Actions $actions): Actions
    {
        $refreshDataAction = Action::new('RefreshData', 'action.refresh_comparison')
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
            ->add(Crud::PAGE_DETAIL, Action::new('aiComparison', 'action.ai_compare')
                ->setIcon('fa fa-robot')->linkToCrudAction('aiComparison'))
            ->add(Crud::PAGE_DETAIL, Action::new('aiComparisonDiff', 'action.ai_analyze')
                ->setIcon('fa fa-chart-simple')->linkToRoute('admin_comparison_ai', static fn (Comparison $comparison) => [
                    'id' => $comparison->getId(),
                    'mode' => 'diff',
                ]))
//            ->addBatchAction($deleteSelectedItemsAction)
        ;
    }

    #[AdminRoute('/{id}/ai', name: 'ai', options: ['methods' => ['GET', 'POST']])]
    public function aiComparison(AdminContext $context, #[CurrentUser] User $user, AiComparison $ai, ConnectorVault $vault, AiConnectorRepository $repository, ComparisonBuilder $builder, AiComparisonReportRepository $reports): Response
    {
        $comparison = $context->getEntity()->getInstance();
        if (!$comparison instanceof Comparison) {
            throw $this->createNotFoundException();
        }
        $request = $context->getRequest();
        $analyzeDiff = $request->query->getString('mode') === 'diff';
        $routeParameters = ['id' => $comparison->getId(), 'mode' => $analyzeDiff ? 'diff' : 'captures'];
        if ($request->isMethod('POST') && !$this->isCsrfTokenValid('ai_compare_'.$comparison->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $session = $request->getSession();
        $draftKey = sprintf('ai_comparison_draft.%d.%d', $user->getId(), $comparison->getId());
        if (!$analyzeDiff) {
            $draftKey .= '.captures';
        }
        $draft = $session->get($draftKey);
        $saved = $reports->findFor($comparison, $user);
        if ($request->isMethod('POST') && $request->request->getString('operation') === 'save') {
            if ($draft === null || !hash_equals($draft['id'], $request->request->getString('draft'))) {
                $this->flash('warning', 'flash.analysis_expired');
            } else {
                $reports->save($comparison, $user, $draft['markdown']);
                $session->remove($draftKey);
                $this->flash('success', 'flash.analysis_saved');
            }

            return $this->redirectToRoute('admin_comparison_ai', $routeParameters, Response::HTTP_SEE_OTHER);
        }

        $choices = [];
        $result = $error = $selected = null;
        $promptPreview = $promptFingerprint = null;
        $canAnalyze = false;
        try {
            $payload = $analyzeDiff
                ? $builder->refreshComparisonData(clone $comparison)->getMainData()
                : $builder->fullCapturePayload($comparison);
            $canAnalyze = $payload !== '[]';
            if ($canAnalyze) {
                if (strlen($payload) > AiComparison::MAX_PAYLOAD_BYTES) {
                    $canAnalyze = false;
                    throw new UserMessageException('error.payload_too_large');
                }
                $choices = $repository->listFor($user, true);
                $prompt = AiComparison::promptFor($analyzeDiff ? AiComparison::DIFF_PROMPT : AiComparison::SYSTEM_PROMPT, $request->getLocale());
                $promptPreview = ['system' => $prompt, 'user' => $payload];
                $promptFingerprint = hash('sha256', $prompt."\n".$payload);
                if ($request->isMethod('POST')) {
                    $selected = $request->request->getInt('connector');
                    if (!hash_equals($promptFingerprint, $request->request->getString('prompt_fingerprint'))) {
                        throw new UserMessageException('error.prompt_changed');
                    }
                    $item = $repository->activeKey($user, $selected);
                    if ($item === null) {
                        throw $this->createAccessDeniedException('Connecteur indisponible.');
                    }
                    $markdown = $ai->explain(AiProvider::from($item['provider']), $item['model'], $vault->open($item['sealed_key']), $payload, $prompt);
                    $draft = ['id' => bin2hex(random_bytes(16)), 'markdown' => $markdown];
                    $session->set($draftKey, $draft);

                    return $this->redirectToRoute('admin_comparison_ai', $routeParameters, Response::HTTP_SEE_OTHER);
                }
            } else {
                $result = $this->trans('error.identical_captures');
            }
        } catch (\JsonException) {
            $error = $this->trans('error.comparison_unreadable');
        } catch (\Symfony\Component\Security\Core\Exception\AccessDeniedException $exception) {
            throw $exception;
        } catch (\DomainException|\RuntimeException $exception) {
            $error = $this->errorMessage($exception);
        }

        return $this->render('admin/ai/compare.html.twig', [
            'comparison' => $comparison, 'choices' => $choices, 'result' => $result, 'error' => $error, 'selected' => $selected, 'canAnalyze' => $canAnalyze,
            'draft' => $draft, 'saved' => $saved, 'promptPreview' => $promptPreview, 'promptFingerprint' => $promptFingerprint,
            'analyzeDiff' => $analyzeDiff,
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
            $this->flash('success', 'flash.comparison_refreshed');
        } catch (\JsonException $exception) {
            $this->flash('warning', 'flash.comparison_unreadable');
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
