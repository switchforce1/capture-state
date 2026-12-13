<?php
declare(strict_types=1);

namespace App\Controller\Admin;

use App\Builder\ComparisonBuilder;
use App\Builder\ReferenceCaptureLister;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Form\ReferenceCaptureType;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use App\Ai\AiProvider;
use App\Repository\AiConnectorRepository;
use App\Repository\AiComparisonAnalysisRepository;
use App\Ai\AiComparison;
use App\Ai\AiFile;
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
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;

use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class ComparisonCrudController extends AbstractCrudController
{
    use InlineFilters;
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
            ->setDefaultSort(['createdAt' => 'DESC'])
            ->setFormThemes(['form/reference_capture.html.twig', '@EasyAdmin/crud/form_theme.html.twig']);
    }

    public function __construct(private readonly AiComparisonAnalysisRepository $analyses)
    {
    }

    /** The detail page also shows the AI analysis history, see crud/detail.html.twig. */
    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        $entity = $responseParameters->get('entity');
        if ($responseParameters->get('pageName') === Crud::PAGE_DETAIL && $entity?->getInstance() instanceof Comparison) {
            $responseParameters->set('ai_history', $this->analyses->listFor($entity->getInstance()));
            // Not computed yet (just created): the page offers to compute it, see comparison/_compute.html.twig.
            $responseParameters->set('comparison_pending', $entity->getInstance()->getMainData() === null);
        }

        return $this->addInlineFilters($responseParameters);
    }

    /** A new comparison opens on its page, which offers to compute it. */
    protected function getRedirectResponseAfterSave(AdminContext $context, string $action): RedirectResponse
    {
        if ($action !== Action::NEW) {
            return parent::getRedirectResponseAfterSave($context, $action);
        }

        return $this->redirect($this->container->get(AdminUrlGenerator::class)
            ->setController(self::class)
            ->setAction(Action::DETAIL)
            ->setEntityId($context->getEntity()->getPrimaryKeyValue())
            ->generateUrl());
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

        if (in_array($pageName, [Crud::PAGE_NEW, Crud::PAGE_EDIT], true)) {
            return $this->formFields($pageName === Crud::PAGE_EDIT);
        }

        return [
            TextField::new('reason', 'field.reason'),
            AssociationField::new('source', 'field.source'),
            AssociationField::new('snapshot1', 'field.snapshot1'),
            AssociationField::new('snapshot2', 'field.snapshot2'),
            DateTimeField::new('createdAt', 'field.created_at'),
            DateTimeField::new('updatedAt', 'field.updated_at'),
        ];
    }

    /**
     * One source per capture, the second one being optional: each capture list
     * is loaded by assets/js/admin/comparison-form.js for the chosen source.
     */
    private function formFields(bool $locked): iterable
    {
        $optionsUrl = $this->generateUrl('admin_comparison_snapshot_options');
        $capture = fn (string $property, string $label, string $side) => TextField::new($property, $label)
            ->setFormType(ReferenceCaptureType::class)
            ->setFormTypeOptions([
                'capture_class' => Snapshot::class,
                'required' => true,
                'disabled' => $locked,
                'invalid_message' => $this->trans('error.comparison_snapshot_source_mismatch'),
                'row_attr' => ['data-compare-snapshot' => $side, 'data-options-url' => $optionsUrl],
            ])
            ->setRequired(true)
            ->setColumns(6);

        yield TextField::new('reason', 'field.reason')->setColumns(12);
        yield AssociationField::new('source', 'field.comparison_source1')
            ->setFormTypeOptions(['disabled' => $locked, 'row_attr' => ['data-compare-source' => '1']])
            ->setColumns(6);
        yield $capture('snapshot1', 'field.snapshot1', '1');
        // Not a Doctrine association, so an entity list with the same widget as the first source.
        yield Field::new('snapshot2Source', 'field.comparison_source2')
            ->setFormType(EntityType::class)
            ->setFormTypeOptions([
                'class' => Source::class,
                'required' => false,
                'disabled' => $locked,
                'placeholder' => 'field.comparison_source2_placeholder',
                'attr' => ['data-ea-widget' => 'ea-autocomplete'],
                'row_attr' => ['data-compare-source' => '2'],
            ])
            ->setColumns(6);
        yield $capture('snapshot2', 'field.snapshot2', '2');
    }

    /** Captures of a source, newest first, loaded by comparison-form.js. */
    #[AdminRoute('/snapshot-options', name: 'snapshot_options', options: ['methods' => ['GET']])]
    public function snapshotOptions(Request $request, ReferenceCaptureLister $captures): JsonResponse
    {
        // A query, unlike find(), always goes through the capture_access filter.
        $source = $this->container->get('doctrine')->getRepository(Source::class)->findOneBy(['id' => $request->query->getInt('id')])
            ?? throw $this->createNotFoundException();

        return new JsonResponse($captures->options($source));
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
    public function aiComparison(AdminContext $context, #[CurrentUser] User $user, AiComparison $ai, ConnectorVault $vault, AiConnectorRepository $repository, ComparisonBuilder $builder, AiComparisonAnalysisRepository $analyses): Response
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


        $choices = [];
        $result = $error = $selected = null;
        $promptPreview = $promptFingerprint = null;
        $canAnalyze = false;
        try {
            // The differences go in the message; complete captures are joined as files.
            $files = $analyzeDiff ? [] : $builder->captureFiles($comparison);
            $payload = $analyzeDiff
                ? $builder->refreshComparisonData(clone $comparison)->getMainData()
                : AiComparison::filesMessage($files);
            $canAnalyze = $payload !== '[]';
            if ($canAnalyze) {
                if (AiComparison::payloadSize($payload, $files) > AiComparison::MAX_PAYLOAD_BYTES) {
                    $canAnalyze = false;
                    throw new UserMessageException('error.payload_too_large', ['limit' => AiComparison::MAX_PAYLOAD_BYTES]);
                }
                $choices = $repository->listFor($user, true);
                $prompt = AiComparison::promptFor($analyzeDiff ? AiComparison::DIFF_PROMPT : AiComparison::SYSTEM_PROMPT, $request->getLocale());
                $promptPreview = ['system' => $prompt, 'user' => $payload, 'files' => $files];
                $promptFingerprint = hash('sha256', implode("\n", [$prompt, $payload, ...array_map(
                    static fn (AiFile $file): string => $file->name."\n".hash('sha256', $file->content),
                    $files,
                )]));
                if ($request->isMethod('POST')) {
                    $selected = $request->request->getInt('connector');
                    if (!hash_equals($promptFingerprint, $request->request->getString('prompt_fingerprint'))) {
                        throw new UserMessageException('error.prompt_changed');
                    }
                    $item = $repository->activeKey($user, $selected);
                    if ($item === null) {
                        throw $this->createAccessDeniedException('Connecteur indisponible.');
                    }
                    $provider = AiProvider::from($item['provider']);
                    $markdown = $analyzeDiff
                        ? $ai->explain($provider, $item['model'], $vault->open($item['sealed_key']), $payload, $prompt)
                        : $ai->explainFiles($provider, $item['model'], $vault->open($item['sealed_key']), $files, $prompt);
                    // Every analysis goes to the history; the page then opens on it.
                    $id = $analyses->record(
                        $comparison, $user,
                        $analyzeDiff ? AiComparisonAnalysisRepository::MODE_DIFF : AiComparisonAnalysisRepository::MODE_CAPTURES,
                        $item['provider'], $item['model'], $request->getLocale(), $markdown,
                    );
                    $this->flash('success', 'flash.analysis_recorded');

                    return $this->redirectToRoute('admin_comparison_ai', $routeParameters + ['analysis' => $id], Response::HTTP_SEE_OTHER);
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
            'promptPreview' => $promptPreview, 'promptFingerprint' => $promptFingerprint, 'analyzeDiff' => $analyzeDiff,
            'history' => $analyses->listFor($comparison), 'openAnalysis' => $request->query->getInt('analysis'),
        ])->setPrivate()->setMaxAge(0);
    }

    #[AdminRoute('/{id}/ai/history', name: 'ai_history', options: ['methods' => ['GET']])]
    public function aiHistory(AdminContext $context, AiComparisonAnalysisRepository $analyses): Response
    {
        $comparison = $context->getEntity()->getInstance();
        if (!$comparison instanceof Comparison) {
            throw $this->createNotFoundException();
        }

        return $this->render('admin/ai/history.html.twig', [
            'comparison' => $comparison,
            'history' => $analyses->listFor($comparison),
            'openAnalysis' => $context->getRequest()->query->getInt('analysis'),
        ])->setPrivate()->setMaxAge(0);
    }

    #[AdminRoute('/{id}/ai/history/{analysis}/delete', name: 'ai_history_delete', options: ['methods' => ['POST'], 'requirements' => ['analysis' => '\d+']])]
    public function deleteAiAnalysis(AdminContext $context, #[CurrentUser] User $user, AiComparisonAnalysisRepository $analyses): Response
    {
        $comparison = $context->getEntity()->getInstance();
        if (!$comparison instanceof Comparison) {
            throw $this->createNotFoundException();
        }
        $request = $context->getRequest();
        $id = (int) $request->attributes->get('analysis');
        if (!$this->isCsrfTokenValid('ai_analysis_delete_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$analyses->delete($comparison, $user, $id)) {
            throw $this->createNotFoundException();
        }
        $this->flash('success', 'flash.analysis_deleted');

        // Back to the page the deletion was made from: the history, the detail or an analysis page.
        $mode = $request->request->getString('return_mode');
        if ($mode === 'detail') {
            return $this->redirect($this->container->get(AdminUrlGenerator::class)
                ->setController(self::class)->setAction(Action::DETAIL)->setEntityId($comparison->getId())
                ->generateUrl().'#ai-history', Response::HTTP_SEE_OTHER);
        }

        return in_array($mode, [AiComparisonAnalysisRepository::MODE_DIFF, AiComparisonAnalysisRepository::MODE_CAPTURES], true)
            ? $this->redirectToRoute('admin_comparison_ai', ['id' => $comparison->getId(), 'mode' => $mode], Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('admin_comparison_ai_history', ['id' => $comparison->getId()], Response::HTTP_SEE_OTHER);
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
