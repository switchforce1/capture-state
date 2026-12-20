<?php

namespace App\Controller\Admin;

use App\Entity\Environment;
use App\Entity\SourceGroup;
use App\Environment\EnvironmentComparison;
use App\Translation\UserRuntimeException;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Entity\User;
use App\Repository\OrganizationRepository;
use App\Translation\TranslatesMessages;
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
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextEditorField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

class SourceGroupCrudController extends AbstractCrudController
{
    use InlineFilters;
    use TranslatesMessages;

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

        return $entity;
    }

    public static function getEntityFqcn(): string
    {
        return SourceGroup::class;
    }

    public function configureActions(Actions $actions): Actions
    {
        $sources = Action::new('groupSources', 'action.view_sources')
            ->setIcon('fa fa-dot-circle')
            ->linkToRoute('admin_source_index', static fn (SourceGroup $group): array => RelatedListLink::filter('sourceGroup', $group->getId()));
        $captures = Action::new('groupSnapshots', 'action.view_snapshots')
            ->setIcon('fa fa-layer-group')
            ->linkToRoute('admin_source_group_snapshot_index', static fn (SourceGroup $group): array => RelatedListLink::filter('sourceGroup', $group->getId()));

        $compareEnvironments = Action::new('compareEnvironments', 'environment.action.compare')
            ->setIcon('fa fa-code-compare')
            ->linkToRoute('admin_source_group_compare_environments', static fn (SourceGroup $group): array => ['id' => $group->getId()]);

        return parent::configureActions($actions)
            ->add(Crud::PAGE_DETAIL, $sources)
            ->add(Crud::PAGE_DETAIL, $captures)
            ->add(Crud::PAGE_DETAIL, $compareEnvironments)
            ->add(Crud::PAGE_INDEX, $sources)
            ->add(Crud::PAGE_INDEX, $captures);
    }

    /**
     * "Staging against prod" in one click: the collection captured in both
     * environments, then compared source by source, see EnvironmentComparison.
     */
    #[AdminRoute('/{id}/compare-environments', name: 'compare_environments', options: ['methods' => ['GET', 'POST'], 'requirements' => ['id' => '\d+']])]
    public function compareEnvironments(Request $request, int $id, EnvironmentComparison $comparison): Response
    {
        $doctrine = $this->container->get('doctrine');
        // Queries, unlike find(), always go through the capture_access filter.
        $group = $doctrine->getRepository(SourceGroup::class)->findOneBy(['id' => $id]) ?? throw $this->createNotFoundException();
        // Any environment the user sees, theirs or shared with them, see EnvironmentRepository.
        $environments = $doctrine->getRepository(Environment::class)->visible($this->getUser());
        // Its default one first, which anyone who sees the collection may capture with.
        $default = $group->getDefaultEnvironment();
        if ($default !== null) {
            $environments = [$default, ...array_filter($environments, static fn (Environment $environment): bool => $environment !== $default)];
        }
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('compare_environments_'.$id, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $pick = static fn (string $field): ?Environment => array_values(array_filter($environments, static fn (Environment $environment): bool => (string) $environment->getId() === $request->request->getString($field)))[0] ?? null;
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
                ->setEntityId($result->getId())
                ->generateUrl());
        }

        // The default one as reference, the next one compared.
        return $this->render('admin/environment/compare.html.twig', [
            'group' => $group,
            'environments' => $environments,
            'selected' => ['first' => $environments[0] ?? null, 'second' => $environments[1] ?? null],
        ]);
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
                        ->restrictToParticipant($organizations->createQueryBuilder('organization'), $user)
                        ->orderBy('organization.name');
                }))
            ->add(DateTimeFilter::new('createdAt', 'field.created_at'));
    }

    public function configureFields(string $pageName): iterable
    {
        if (in_array($pageName, [Crud::PAGE_INDEX, Crud::PAGE_DETAIL])) {
            return [
                TextField::new('name', 'field.name'),
                $pageName === Crud::PAGE_DETAIL
                    ? TextEditorField::new('description', 'field.description')->setTemplatePath('admin/field/source_group_description.html.twig')
                    : TextField::new('description', 'field.description')->formatValue(
                        static fn (?string $value): ?string => $value === null ? null : html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    ),
                TextField::new('teamName', 'field.team')->onlyOnIndex()->setSortable(false),
                TextField::new('organizationName', 'field.organization')->onlyOnIndex()->setSortable(false),
                IntegerField::new('retentionDays', 'field.retention_days')
                    ->formatValue(fn (?int $days): string => $days === null
                        ? $this->trans('field.retention_forever')
                        : $this->trans('field.retention_value', ['days' => $days])),
                AssociationField::new('defaultEnvironment', 'field.default_environment')
                    ->setSortable(false),
                TextareaField::new('comparisonRulesText', 'field.comparison_rules')
                    ->setTemplatePath('admin/field/comparison_rules.html.twig'),
                DateTimeField::new('createdAt', 'field.created_at'),
                DateTimeField::new('updatedAt', 'field.updated_at'),
                AssociationField::new('sources', 'field.sources'),
            ];
        }
        return [
            TextField::new('name', 'field.name'),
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
