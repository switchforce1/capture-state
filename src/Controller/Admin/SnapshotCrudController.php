<?php

namespace App\Controller\Admin;

use App\Organization\CollectionAccess;
use App\Ai\AiUsage;
use App\Ai\AiCaptureQuestion;
use App\Ai\AiCheckSuggester;
use App\Ai\AiProvider;
use App\Ai\ConnectorVault;
use App\Builder\ComparisonBuilder;
use App\Builder\SnapshotBuilder;
use App\Entity\Environment;
use App\Entity\Snapshot;
use App\Entity\Source;
use App\Entity\User;
use App\Identifier\MapUuid;
use App\Identifier\Uuids;
use App\Repository\AiConnectorRepository;
use App\Repository\CaptureScheduleRepository;
use App\Repository\AiSnapshotQuestionRepository;
use App\Translation\TranslatesMessages;
use App\Translation\UserMessageException;
use App\Translation\UserRuntimeException;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class SnapshotCrudController extends AbstractCrudController
{
    use InlineFilters;
    use TranslatesMessages;
    use EditorActions;

    /** Session key of a question that failed, per capture. */
    private const DRAFT = 'ai_chat_draft_';
    /** Session key of the rules the AI suggested for a capture, see AiCheckSuggester. */
    private const SUGGESTIONS = 'check_suggestions_';

    public function __construct(
        private readonly AiConnectorRepository $connectors,
        private readonly AiSnapshotQuestionRepository $questions,
        private readonly ComparisonBuilder $comparisonBuilder,
        private readonly AiUsage $aiUsage,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return Snapshot::class;
    }

    public function configureActions(Actions $actions): Actions
    {
        // A capture comes from a request, never from a form: the global action picks the source to capture.
        $capture = Action::new('captureSource', 'action.capture_source')
            ->setIcon('fa fa-camera')
            ->linkToRoute('admin_snapshot_capture')
            ->createAsGlobalAction()
            ->addCssClass('btn btn-primary');

        $ask = Action::new('askAi', 'action.ask_ai')
            ->setIcon('fa fa-robot')
            ->linkToUrl('#ai-chat');
        $suggest = Action::new('suggestChecks', 'check_suggestion.action')
            ->setIcon('fa fa-wand-magic-sparkles')
            ->linkToRoute('admin_snapshot_suggest_checks', static fn (Snapshot $snapshot): array => ['id' => $snapshot->getUuid()]);

        return $this->forEditorsOnly($actions
            ->disable(Action::NEW, Action::EDIT)
            ->add(Crud::PAGE_INDEX, $capture)
            ->add(Crud::PAGE_DETAIL, $ask)
            ->add(Crud::PAGE_DETAIL, $suggest)
            ->add(Crud::PAGE_INDEX, $this->permissionsAction('capture'))
            ->add(Crud::PAGE_DETAIL, $this->permissionsAction('capture')));
    }

    /**
     * The conversation with the AI on the capture page: every question and its
     * answer, oldest first, and what the next question would send.
     */
    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        $snapshot = $responseParameters->get('entity')?->getInstance();
        if ($responseParameters->get('pageName') === Crud::PAGE_DETAIL && $snapshot instanceof Snapshot) {
            /** @var User $user */
            $user = $this->getUser();
            $request = $this->getContext()->getRequest();
            try {
                $files = $this->comparisonBuilder->snapshotFiles($snapshot);
            } catch (\JsonException) {
                $files = [];
            }
            // A question that failed comes back in the composer, with its connector.
            $draft = $request->getSession()->remove(self::DRAFT.$snapshot->getId());
            $responseParameters->set('ai_chat', [
                'texts' => 'ai_question',
                // A chatbot: a floating button opens the conversation in a side panel.
                'panel' => true,
                'scope' => $this->trans('ai_question.scope'),
                'ask_url' => $this->generateUrl('admin_snapshot_ask', ['id' => $snapshot->getUuid()]),
                'delete_route' => 'admin_snapshot_ask_delete',
                'subject_id' => $snapshot->getUuid(),
                'csrf_id' => 'ai_ask_'.$snapshot->getId(),
                'history' => $this->questions->listFor($snapshot),
                'choices' => $this->connectors->listFor($user, true),
                'prompt' => AiCaptureQuestion::promptFor($request->getLocale()),
                'files' => $files,
                'context_size' => AiCaptureQuestion::CONTEXT_EXCHANGES,
                'max_length' => AiCaptureQuestion::MAX_QUESTION_LENGTH,
                'question' => is_array($draft) ? (string) ($draft['question'] ?? '') : '',
                'selected' => is_array($draft) ? (int) ($draft['connector'] ?? 0) : 0,
            ]);
        }

        return $this->addInlineFilters($responseParameters);
    }

    /**
     * Sends a question in plain language about a capture and its source to one
     * of the user's AI connectors, with the latest in-scope exchanges of its
     * conversation, then goes back to the conversation on the capture page. A
     * question outside this scope gets a fixed refusal, see AiCaptureQuestion.
     */
    #[AdminRoute('/{id}/ask', name: 'ask', options: ['methods' => ['GET', 'POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
    public function askAi(
        Request $request,
        #[CurrentUser] User $user,
        AiCaptureQuestion $ai,
        ConnectorVault $vault,
        Uuids $uuids,
        #[Autowire(service: 'limiter.ai_question')] RateLimiterFactoryInterface $limiter,
    ): Response {
        $snapshot = $this->findSnapshot($request);
        if (!$request->isMethod('POST')) {
            return $this->redirectToConversation($snapshot);
        }
        if (!$this->isCsrfTokenValid('ai_ask_'.$snapshot->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $question = $request->request->getString('question');
        $selected = $uuids->id('ai_connector', $request->request->getString('connector')) ?? 0;
        try {
            $question = AiCaptureQuestion::question($question);
            // Only the user's own enabled connectors can be used; the key stays on the server.
            $item = $selected === 0 ? null : $this->connectors->activeKey($user, $selected);
            if ($item === null) {
                throw new UserMessageException('error.ai_connector_unavailable');
            }
            if (!$limiter->create('user-'.$user->getId())->consume()->isAccepted()) {
                throw new UserMessageException('error.ai_question_rate_limited');
            }
            $answer = $this->aiUsage->within((int) $user->getId(), $selected, AiUsage::FEATURE_CHAT, null, fn (): ?string => $ai->ask(
                AiProvider::from($item['provider']), $item['model'], $vault->open($item['sealed_key']),
                AiCaptureQuestion::message($snapshot, $question, $this->questions->listFor($snapshot)),
                $this->comparisonBuilder->snapshotFiles($snapshot), $request->getLocale(),
            ));
            // Out of scope: what the AI wrote is dropped, the refusal is recorded in its place.
            $id = $this->questions->record(
                $snapshot, $user, $question, $answer !== null, $item['provider'], $item['model'], $request->getLocale(),
                $answer ?? $this->trans('ai_question.out_of_scope'),
            );

            return $this->redirectToConversation($snapshot, 'question-'.$uuids->uuid('ai_snapshot_question', $id));
        } catch (\JsonException) {
            $this->flash('warning', 'error.comparison_unreadable');
        } catch (\DomainException|\RuntimeException $exception) {
            $this->addFlash('warning', $this->errorMessage($exception));
        }
        $request->getSession()->set(self::DRAFT.$snapshot->getId(), ['question' => mb_substr($request->request->getString('question'), 0, AiCaptureQuestion::MAX_QUESTION_LENGTH), 'connector' => $selected]);

        return $this->redirectToConversation($snapshot);
    }

    /**
     * The verifications the AI suggested for the capture, to add to a schedule that captures its
     * source, and the form that asks for them. The suggestions stay in the session, already
     * validated: adding them never trusts rules posted by the browser.
     */
    #[AdminRoute('/{id}/suggest-checks', name: 'suggest_checks', options: ['methods' => ['GET'], 'requirements' => ['id' => Uuids::PATTERN]])]
    public function suggestChecks(Request $request, #[CurrentUser] User $user, CaptureScheduleRepository $schedules): Response
    {
        $snapshot = $this->findSnapshot($request);
        $source = $snapshot->getSource() ?? throw $this->createNotFoundException();

        return $this->render('admin/snapshot/suggest_checks.html.twig', [
            'snapshot' => $snapshot,
            'suggestions' => $request->getSession()->get(self::SUGGESTIONS.$snapshot->getId(), []),
            'schedules' => $schedules->capturing($source),
            'connectors' => $this->connectors->listFor($user, true),
            'selected' => $request->query->getString('connector'),
            'max' => AiCheckSuggester::MAX,
        ]);
    }

    /** Sends the capture to one of the user's connectors, as its chatbot does, and keeps the valid rules it suggests. */
    #[AdminRoute('/{id}/suggest-checks', name: 'suggest_checks_ask', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
    public function askCheckSuggestions(
        Request $request,
        #[CurrentUser] User $user,
        AiCheckSuggester $suggester,
        ConnectorVault $vault,
        Uuids $uuids,
        #[Autowire(service: 'limiter.ai_question')] RateLimiterFactoryInterface $limiter,
    ): Response {
        $snapshot = $this->findSnapshot($request);
        if (!$this->isCsrfTokenValid('check_suggestions_'.$snapshot->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $selected = $uuids->id('ai_connector', $request->request->getString('connector')) ?? 0;
        try {
            // Only the user's own enabled connectors can be used; the key stays on the server.
            $item = $selected === 0 ? null : $this->connectors->activeKey($user, $selected);
            if ($item === null) {
                throw new UserMessageException('error.ai_connector_unavailable');
            }
            if (!$limiter->create('user-'.$user->getId())->consume()->isAccepted()) {
                throw new UserMessageException('error.ai_question_rate_limited');
            }
            $suggestions = $this->aiUsage->within((int) $user->getId(), $selected, AiUsage::FEATURE_SUGGESTION, null, fn (): array => $suggester->suggest(
                AiProvider::from($item['provider']), $item['model'], $vault->open($item['sealed_key']),
                $snapshot, $this->comparisonBuilder->snapshotFiles($snapshot), $request->getLocale(),
            ));
            $request->getSession()->set(self::SUGGESTIONS.$snapshot->getId(), $suggestions);
            $this->flash('success', 'check_suggestion.flash.suggested', ['count' => count($suggestions)]);
        } catch (\JsonException) {
            $this->flash('warning', 'error.comparison_unreadable');
        } catch (\DomainException|\RuntimeException $exception) {
            $this->addFlash('warning', $this->errorMessage($exception));
        }

        return $this->redirect($this->generateUrl('admin_snapshot_suggest_checks', ['id' => $snapshot->getUuid(), 'connector' => $request->request->getString('connector')]), Response::HTTP_SEE_OTHER);
    }

    /** Adds the chosen suggestions to a schedule that captures the source, after those it has. */
    #[AdminRoute('/{id}/suggest-checks/add', name: 'suggest_checks_add', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN]])]
    public function addSuggestedChecks(Request $request, CaptureScheduleRepository $schedules, EntityManagerInterface $manager): Response
    {
        $snapshot = $this->findSnapshot($request);
        $source = $snapshot->getSource() ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('check_suggestions_'.$snapshot->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $back = $this->redirect($this->generateUrl('admin_snapshot_suggest_checks', ['id' => $snapshot->getUuid()]), Response::HTTP_SEE_OTHER);
        $suggestions = $request->getSession()->get(self::SUGGESTIONS.$snapshot->getId(), []);
        $chosen = array_values(array_intersect_key($suggestions, array_flip(array_map('intval', $request->request->all('rules')))));
        if ($chosen === []) {
            $this->flash('warning', 'check_suggestion.flash.none_chosen');

            return $back;
        }
        // Only a schedule of this source, among those the user sees.
        $schedule = null;
        foreach ($schedules->capturing($source) as $candidate) {
            if ($candidate->getUuid() === $request->request->getString('schedule')) {
                $schedule = $candidate;
            }
        }
        if ($schedule === null) {
            $this->flash('warning', 'check_suggestion.flash.no_schedule');

            return $back;
        }

        $result = $schedule->addChecks(array_column($chosen, 'rule'));
        $manager->flush();
        if ($result['full']) {
            $this->flash('warning', 'error.check_too_many');
        }
        $this->flash('success', 'check_suggestion.flash.added', ['count' => $result['added'], 'name' => (string) $schedule->getName()]);

        return $this->redirect($this->generateUrl('admin_capture_schedule_detail', ['entityId' => $schedule->getUuid()]), Response::HTTP_SEE_OTHER);
    }

    #[AdminRoute('/{id}/ask/{question}/delete', name: 'ask_delete', options: ['methods' => ['POST'], 'requirements' => ['id' => Uuids::PATTERN, 'question' => Uuids::PATTERN]])]
    public function deleteAiQuestion(Request $request, #[CurrentUser] User $user, #[MapUuid('ai_snapshot_question')] int $question): Response
    {
        $snapshot = $this->findSnapshot($request);
        if (!$this->isCsrfTokenValid('ai_question_delete_'.$question, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->questions->delete($snapshot, $user, $question)) {
            throw $this->createNotFoundException();
        }
        $this->flash('success', 'flash.ai_question_deleted');

        return $this->redirectToConversation($snapshot);
    }

    private function redirectToConversation(Snapshot $snapshot, string $anchor = 'ai-chat'): Response
    {
        return $this->redirect($this->generateUrl('admin_snapshot_detail', ['entityId' => $snapshot->getUuid()]).'#'.$anchor, Response::HTTP_SEE_OTHER);
    }

    /** A query, unlike find(), always goes through the capture_access filter. */
    private function findSnapshot(Request $request): Snapshot
    {
        return $this->container->get('doctrine')->getRepository(Snapshot::class)
            ->findOneBy(['uuid' => $request->attributes->get('id')]) ?? throw $this->createNotFoundException();
    }

    /** Captures the chosen source, then opens the new capture. */
    #[AdminRoute('/capture', name: 'capture', options: ['methods' => ['GET', 'POST']])]
    public function captureSource(Request $request, SnapshotBuilder $snapshotBuilder, EntityManagerInterface $manager, CollectionAccess $access, Workspace $workspace): Response
    {
        $error = null;
        // Of the current organization; a query, unlike find(), always goes through the capture_access filter.
        $sources = $workspace->restrict($manager->getRepository(Source::class)->createQueryBuilder('source'))->orderBy('source.label', 'ASC')->getQuery()->getResult();
        $chosen = $request->request->getString('source') ?: $request->query->getString('source');
        $environments = $manager->getRepository(Environment::class)->visible($this->getUser());
        // The current one at first; nothing chosen is the collection's default.
        $chosenEnvironment = $request->request->getString('environment', $workspace->isElsewhere() ? '' : (string) $workspace->environment()?->getUuid());
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('capture_source', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $source = $manager->getRepository(Source::class)->findOneBy(['uuid' => Uuids::valid($chosen)]) ?? throw $this->createNotFoundException();
            $access->denyUnlessActionable($source);
            try {
                $environment = $this->chosenEnvironment($source, $chosenEnvironment, $manager) ?? $source->getSourceGroup()?->getDefaultEnvironment();
                $snapshot = $snapshotBuilder->buildSnapshot($source, null, $environment) ?? throw new UserRuntimeException('error.no_snapshot');
                $manager->persist($snapshot);
                $manager->flush();
                if ($snapshot->getStatusCode() >= 400) {
                    $this->flash('warning', 'flash.snapshot_created_http_error', ['status' => $snapshot->getStatusCode()]);
                } else {
                    $this->flash('success', 'flash.snapshot_created');
                }

                return $this->redirectToRoute('admin_snapshot_detail', ['entityId' => $snapshot->getUuid()]);
            } catch (\RuntimeException $exception) {
                $error = $this->errorMessage($exception);
            }
        }

        $groups = [];
        foreach ($sources as $source) {
            $groups[$source->getSourceGroup()?->getName() ?? ''][] = $source;
        }
        ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);

        return $this->render('admin/snapshot/capture.html.twig', [
            'groups' => $groups,
            'chosen' => $chosen,
            'environments' => $environments,
            'chosen_environment' => $chosenEnvironment,
            'error' => $error,
        ]);
    }

    /**
     * The environment posted with the capture: one shared with the user, or the collection's
     * default one, which anyone who sees the collection may use; null for the collection's default.
     */
    private function chosenEnvironment(Source $source, string $uuid, EntityManagerInterface $manager): ?Environment
    {
        if (!Uuids::isValid($uuid)) {
            return null;
        }
        $environment = $manager->getRepository(Environment::class)->findOneBy(['uuid' => $uuid]);
        if ($environment === null || !($environment->isSharedWith($this->getUser()) || $environment === $source->getSourceGroup()?->getDefaultEnvironment())) {
            throw new UserRuntimeException('snapshot_capture.unknown_environment');
        }

        return $environment;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.snapshot.singular')
            ->setEntityLabelInPlural('entity.snapshot.plural')
            ->setDefaultSort(['createdAt' => 'DESC'])
            ->overrideTemplate('crud/detail', 'admin/snapshot/detail.html.twig')
            ->overrideTemplate('crud/edit', 'admin/snapshot/edit.html.twig');
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('source', 'field.source'))
            ->add(EntityFilter::new('sourceGroupSnapshot', 'field.group_snapshot'))
            ->add(DateTimeFilter::new('createdAt', 'field.captured_at'));
    }

    public function configureFields(string $pageName): iterable
    {
        if ($pageName === Crud::PAGE_INDEX) {
            return [
                TextField::new('uuid', 'field.uuid'),
                AssociationField::new('source', 'field.source'),
                AssociationField::new('sourceGroupSnapshot', 'field.group_snapshot'),
                $this->permissionsField(),
                IntegerField::new('statusCode', 'field.http_status')->setNumberFormat('%d'),
                Field::new('unchanged', 'field.snapshot_unchanged')
                    ->setSortable(false)
                    ->setTemplatePath('admin/field/snapshot_unchanged.html.twig'),
                // A number, not the results: EasyAdmin cannot format a list of arrays. The template reads them.
                Field::new('failedChecks', 'field.snapshot_checks')
                    ->setSortable(false)
                    ->setTemplatePath('admin/field/snapshot_checks.html.twig'),
                DateTimeField::new('createdAt', 'field.captured_at'),
                DateTimeField::new('updatedAt', 'field.updated_at'),
            ];
        }
        if ($pageName == Crud::PAGE_DETAIL) {
            return [
                TextField::new('uuid', 'field.uuid'),
                AssociationField::new('source', 'field.source'),
                AssociationField::new('sourceGroupSnapshot', 'field.group_snapshot'),
                $this->permissionsField(),
                Field::new('unchanged', 'field.snapshot_unchanged')
                    ->setTemplatePath('admin/field/snapshot_unchanged.html.twig'),
                DateTimeField::new('createdAt', 'field.captured_at'),
                DateTimeField::new('updatedAt', 'field.updated_at'),
            ];
        }
        return [];
    }
}
