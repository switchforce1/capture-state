<?php
declare(strict_types=1);

namespace App\Controller\Admin;

use App\Builder\ComparisonBuilder;
use App\Builder\ReferenceCaptureLister;
use App\Comparison\ChangedPaths;
use App\Comparison\ComparisonRules;
use App\Comparison\RulePath;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Form\ReferenceCaptureType;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use App\Ai\AiUsage;
use App\Ai\AiProvider;
use App\Repository\AiConnectorRepository;
use App\Repository\AiComparisonAnalysisRepository;
use App\Repository\AiComparisonQuestionRepository;
use App\Ai\AiComparisonQuestion;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use App\Ai\AiComparison;
use App\Ai\AiFile;
use App\Ai\ConnectorVault;
use App\Entity\User;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\HttpFoundation\Response;
use App\Entity\Comparison;
use App\Identifier\MapUuid;
use App\Identifier\Uuids;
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
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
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

    /** Session key of a question that failed, per comparison. */
    private const DRAFT = 'ai_comparison_chat_draft_';

    public function __construct(
        private readonly AiComparisonAnalysisRepository $analyses,
        private readonly AiComparisonQuestionRepository $questions,
        private readonly AiConnectorRepository $connectors,
        private readonly AiComparisonQuestion $chatAi,
        private readonly AiUsage $aiUsage,
    ) {
    }

    /** The detail page also shows the AI analysis history, see crud/detail.html.twig. */
    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        $entity = $responseParameters->get('entity');
        if ($responseParameters->get('pageName') === Crud::PAGE_DETAIL && $entity?->getInstance() instanceof Comparison) {
            $responseParameters->set('ai_history', $this->analyses->listFor($entity->getInstance()));
            // Not computed yet (just created): the page offers to compute it, see comparison/_compute.html.twig.
            $responseParameters->set('comparison_pending', $entity->getInstance()->getMainData() === null);
            $responseParameters->set('comparison_chat', $this->chat($entity->getInstance()));
            // Each changed path can become an ignore rule, see ignorePath().
            $responseParameters->set('changed_paths', ChangedPaths::of($entity->getInstance()));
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
            // Fields removed and types changed, see ComparisonBuilder::breaking().
            IntegerField::new('breakingChanges', 'field.breaking_changes')
                ->setTemplatePath('admin/field/breaking_changes.html.twig'),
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
        $source = $this->container->get('doctrine')->getRepository(Source::class)->findOneBy(['uuid' => Uuids::valid($request->query->getString('id'))])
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
            ->add(Crud::PAGE_DETAIL, Action::new('askAi', 'action.ask_ai')
                ->setIcon('fa fa-comments')->linkToUrl('#ai-chat'))
            ->add(Crud::PAGE_DETAIL, Action::new('aiComparison', 'action.ai_compare')
                ->setIcon('fa fa-robot')->linkToCrudAction('aiComparison'))
            ->add(Crud::PAGE_DETAIL, Action::new('aiComparisonDiff', 'action.ai_analyze')
                ->setIcon('fa fa-chart-simple')->linkToRoute('admin_comparison_ai', static fn (Comparison $comparison) => [
                    'id' => $comparison->getUuid(),
                    'mode' => 'diff',
                ]))
//            ->addBatchAction($deleteSelectedItemsAction)
        ;
    }

    #[AdminRoute('/{id}/ai', name: 'ai', options: ['methods' => ['GET', 'POST']])]
    public function aiComparison(AdminContext $context, #[CurrentUser] User $user, AiComparison $ai, ConnectorVault $vault, AiConnectorRepository $repository, ComparisonBuilder $builder, AiComparisonAnalysisRepository $analyses, Uuids $uuids): Response
    {
        $comparison = $context->getEntity()->getInstance();
        if (!$comparison instanceof Comparison) {
            throw $this->createNotFoundException();
        }
        $request = $context->getRequest();
        $analyzeDiff = $request->query->getString('mode') === 'diff';
        $routeParameters = ['id' => $comparison->getUuid(), 'mode' => $analyzeDiff ? 'diff' : 'captures'];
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
                ? ComparisonBuilder::masked($comparison, (string) $builder->refreshComparisonData(clone $comparison)->getMainData())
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
                    $selected = $uuids->id('ai_connector', $request->request->getString('connector')) ?? 0;
                    if (!hash_equals($promptFingerprint, $request->request->getString('prompt_fingerprint'))) {
                        throw new UserMessageException('error.prompt_changed');
                    }
                    $item = $repository->activeKey($user, $selected);
                    if ($item === null) {
                        throw $this->createAccessDeniedException('Connecteur indisponible.');
                    }
                    $provider = AiProvider::from($item['provider']);
                    $markdown = $this->aiUsage->within((int) $user->getId(), $selected, AiUsage::FEATURE_ANALYSIS, null, static fn (): string => $analyzeDiff
                        ? $ai->explain($provider, $item['model'], $vault->open($item['sealed_key']), $payload, $prompt)
                        : $ai->explainFiles($provider, $item['model'], $vault->open($item['sealed_key']), $files, $prompt));
                    // Every analysis goes to the history; the page then opens on it.
                    $id = $analyses->record(
                        $comparison, $user,
                        $analyzeDiff ? AiComparisonAnalysisRepository::MODE_DIFF : AiComparisonAnalysisRepository::MODE_CAPTURES,
                        $item['provider'], $item['model'], $request->getLocale(), $markdown,
                    );
                    $this->flash('success', 'flash.analysis_recorded');

                    return $this->redirectToRoute('admin_comparison_ai', $routeParameters + ['analysis' => $uuids->uuid('ai_comparison_analysis', $id)], Response::HTTP_SEE_OTHER);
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
            'history' => $analyses->listFor($comparison), 'openAnalysis' => $request->query->getString('analysis'),
        ])->setPrivate()->setMaxAge(0);
    }

    /**
     * The conversation with the AI on the comparison page: every exchange,
     * oldest first, and what the next question would send.
     *
     * @return array<string, mixed>
     */
    private function chat(Comparison $comparison): array
    {
        /** @var User $user */
        $user = $this->getUser();
        $request = $this->getContext()?->getRequest() ?? throw new \LogicException('No request.');
        $files = [];
        try {
            $files = $this->chatAi->files($comparison);
        } catch (\JsonException|\InvalidArgumentException) {
        }
        // A question that failed comes back in the composer, with its connector.
        $draft = $request->getSession()->remove(self::DRAFT.$comparison->getId());

        return [
            'texts' => 'ai_comparison_chat',
            // A chatbot: a floating button opens the conversation in a side panel.
            'panel' => true,
            'ask_url' => $this->generateUrl('admin_comparison_ask', ['id' => $comparison->getUuid()]),
            'delete_route' => 'admin_comparison_ask_delete',
            'subject_id' => $comparison->getUuid(),
            'csrf_id' => 'ai_comparison_ask_'.$comparison->getId(),
            'scope' => $this->trans('ai_comparison_chat.scope'),
            'history' => $this->questions->listFor($comparison),
            'choices' => $this->connectors->listFor($user, true),
            'files' => $files,
            'context_size' => AiComparisonQuestion::CONTEXT_EXCHANGES,
            'max_length' => AiComparisonQuestion::MAX_QUESTION_LENGTH,
            'question' => is_array($draft) ? (string) ($draft['question'] ?? '') : '',
            'selected' => is_array($draft) ? (int) ($draft['connector'] ?? 0) : 0,
        ];
    }

    /**
     * Sends a question about the comparison, its two captures and their
     * differences to one of the user's AI connectors, then goes back to the
     * conversation. A question outside this scope gets a fixed refusal, see
     * AiComparisonQuestion.
     */
    #[AdminRoute('/{id}/ask', name: 'ask', options: ['methods' => ['GET', 'POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
    public function askAi(
        Request $request,
        #[CurrentUser] User $user,
        ConnectorVault $vault,
        Uuids $uuids,
        #[Autowire(service: 'limiter.ai_question')] RateLimiterFactoryInterface $limiter,
    ): Response {
        $comparison = $this->findComparison($request);
        if (!$request->isMethod('POST')) {
            return $this->redirectToConversation($comparison);
        }
        if (!$this->isCsrfTokenValid('ai_comparison_ask_'.$comparison->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $selected = $uuids->id('ai_connector', $request->request->getString('connector')) ?? 0;
        try {
            $question = AiComparisonQuestion::question($request->request->getString('question'));
            // Only the user's own enabled connectors can be used; the key stays on the server.
            $item = $selected === 0 ? null : $this->connectors->activeKey($user, $selected);
            if ($item === null) {
                throw new UserMessageException('error.ai_connector_unavailable');
            }
            if (!$limiter->create('user-'.$user->getId())->consume()->isAccepted()) {
                throw new UserMessageException('error.ai_question_rate_limited');
            }
            $answer = $this->aiUsage->within((int) $user->getId(), $selected, AiUsage::FEATURE_CHAT, null, fn (): ?string => $this->chatAi->ask(
                AiProvider::from($item['provider']), $item['model'], $vault->open($item['sealed_key']),
                AiComparisonQuestion::message($comparison, $question, $this->questions->listFor($comparison)),
                $this->chatAi->files($comparison), $request->getLocale(),
            ));
            // Out of scope: what the AI wrote is dropped, the refusal is recorded in its place.
            $id = $this->questions->record(
                $comparison, $user, $question, $answer !== null, $item['provider'], $item['model'], $request->getLocale(),
                $answer ?? $this->trans('ai_comparison_chat.out_of_scope'),
            );

            return $this->redirectToConversation($comparison, 'question-'.$uuids->uuid('ai_comparison_question', $id));
        } catch (\JsonException) {
            $this->flash('warning', 'error.comparison_unreadable');
        } catch (\DomainException|\RuntimeException $exception) {
            $this->addFlash('warning', $this->errorMessage($exception));
        }
        $request->getSession()->set(self::DRAFT.$comparison->getId(), [
            'question' => mb_substr($request->request->getString('question'), 0, AiComparisonQuestion::MAX_QUESTION_LENGTH),
            'connector' => $selected,
        ]);

        return $this->redirectToConversation($comparison);
    }

    #[AdminRoute('/{id}/ask/{question}/delete', name: 'ask_delete', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN, 'question' => Uuids::PATTERN]])]
    public function deleteAiQuestion(Request $request, #[CurrentUser] User $user, #[MapUuid('ai_comparison_question')] int $question): Response
    {
        $comparison = $this->findComparison($request);
        if (!$this->isCsrfTokenValid('ai_question_delete_'.$question, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->questions->delete($comparison, $user, $question)) {
            throw $this->createNotFoundException();
        }
        $this->flash('success', 'flash.ai_question_deleted');

        return $this->redirectToConversation($comparison);
    }

    private function redirectToConversation(Comparison $comparison, string $anchor = 'ai-chat'): Response
    {
        return $this->redirect($this->generateUrl('admin_comparison_detail', ['entityId' => $comparison->getUuid()]).'#'.$anchor, Response::HTTP_SEE_OTHER);
    }

    /** A query, unlike find(), always goes through the capture_access filter. */
    private function findComparison(Request $request): Comparison
    {
        return $this->container->get('doctrine')->getRepository(Comparison::class)
            ->findOneBy(['uuid' => $request->attributes->get('id')]) ?? throw $this->createNotFoundException();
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
            'openAnalysis' => $context->getRequest()->query->getString('analysis'),
        ])->setPrivate()->setMaxAge(0);
    }

    #[AdminRoute('/{id}/ai/history/{analysis}/delete', name: 'ai_history_delete', options: ['methods' => ['POST'], 'requirements' => ['analysis' => Uuids::PATTERN]])]
    public function deleteAiAnalysis(AdminContext $context, #[CurrentUser] User $user, AiComparisonAnalysisRepository $analyses, #[MapUuid('ai_comparison_analysis')] int $analysis): Response
    {
        $comparison = $context->getEntity()->getInstance();
        if (!$comparison instanceof Comparison) {
            throw $this->createNotFoundException();
        }
        $request = $context->getRequest();
        if (!$this->isCsrfTokenValid('ai_analysis_delete_'.$analysis, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$analyses->delete($comparison, $user, $analysis)) {
            throw $this->createNotFoundException();
        }
        $this->flash('success', 'flash.analysis_deleted');

        // Back to the page the deletion was made from: the history, the detail or an analysis page.
        $mode = $request->request->getString('return_mode');
        if ($mode === 'detail') {
            return $this->redirect($this->container->get(AdminUrlGenerator::class)
                ->setController(self::class)->setAction(Action::DETAIL)->setEntityId($comparison->getUuid())
                ->generateUrl().'#ai-history', Response::HTTP_SEE_OTHER);
        }

        return in_array($mode, [AiComparisonAnalysisRepository::MODE_DIFF, AiComparisonAnalysisRepository::MODE_CAPTURES], true)
            ? $this->redirectToRoute('admin_comparison_ai', ['id' => $comparison->getUuid(), 'mode' => $mode], Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('admin_comparison_ai_history', ['id' => $comparison->getUuid()], Response::HTTP_SEE_OTHER);
    }

    /**
     * "Ignore this field": an ignore rule for a changed path, on the source of the
     * first capture or on its collection, then the comparison computed again.
     */
    #[AdminRoute('/{id}/ignore-path', name: 'ignore_path', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
    public function ignorePath(Request $request, string $id, ComparisonBuilder $comparisonBuilder): RedirectResponse
    {
        $doctrine = $this->container->get('doctrine');
        // A query, unlike find(), always goes through the capture_access filter.
        $comparison = $doctrine->getRepository(Comparison::class)->findOneBy(['uuid' => $id]) ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('comparison_ignore_'.$comparison->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $url = $this->container->get(AdminUrlGenerator::class)
            ->setController(self::class)->setAction(Action::DETAIL)->setEntityId($id)->generateUrl().'#technical-comparison';
        $source = $comparison->getSnapshot1()?->getSource() ?? throw $this->createNotFoundException();
        $target = $request->request->getString('scope') === 'collection' ? $source->getSourceGroup() : $source;
        try {
            $path = RulePath::parse($request->request->getString('path'));
        } catch (\InvalidArgumentException $exception) {
            $this->flash('danger', 'comparison_rules.error.ignore_path');

            return $this->redirect($url);
        }
        if ($target === null) {
            throw $this->createNotFoundException();
        }
        $rules = ComparisonRules::fromArrays($target->getComparisonRules());
        if (count($rules->toArray()) >= ComparisonRules::MAX_RULES) {
            $this->flash('danger', 'comparison_rules.error.too_many', ['max' => ComparisonRules::MAX_RULES, 'line' => ComparisonRules::MAX_RULES]);

            return $this->redirect($url);
        }
        $target->setComparisonRules($rules->withIgnored($path)->toArray());
        try {
            $comparisonBuilder->refreshComparisonData($comparison);
            $comparison->setUpdatedAt(new \DateTimeImmutable());
        } catch (\JsonException) {
            $this->flash('warning', 'flash.comparison_unreadable');
        }
        $doctrine->getManager()->flush();
        $this->flash('success', $target === $source ? 'comparison_rules.ignored_source' : 'comparison_rules.ignored_collection', [
            'path' => $path->path,
            'name' => $target === $source ? (string) $source->getLabel() : (string) $target->getName(),
        ]);

        return $this->redirect($url);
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
            ->findOneBy(['uuid' => Uuids::valid($id)]) ?? throw $this->createNotFoundException();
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
            ->setEntityId($comparison->getUuid())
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
