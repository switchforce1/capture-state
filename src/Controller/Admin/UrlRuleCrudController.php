<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditLog;
use App\Entity\Organization;
use App\Entity\Team;
use App\Entity\UrlRule;
use App\Entity\User;
use App\Http\UrlBlocklist;
use App\Organization\OrganizationRoles;
use App\Repository\OrganizationRepository;
use App\Translation\TranslatesMessages;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The addresses sources may not use, see UrlBlocklist: every one for an application administrator, those of
 * the organizations they own, and their groups', for anyone else. The form chooses who a rule is for: by
 * default, everyone the user can choose; ?scope=team-<uuid> (the page of a group) proposes another one.
 * The members of an organization read its own rules and those of their groups (all its groups' for its admins).
 */
#[AdminRoute('/url-rules', name: 'url_rules')]
final class UrlRuleCrudController extends AbstractCrudController
{
  use InlineFilters;
  use TranslatesMessages;

  private const string EVERYONE = 'everyone';

  /** @var list<Organization>|null */
  private ?array $organizations = null;
  /** @var array{whole: list<Organization>, organizations: list<Organization>, teams: list<Team>}|null */
  private ?array $seen = null;

  public function __construct(
    private readonly AuditLog $audit,
    private readonly OrganizationRepository $organizationRepository,
    private readonly Workspace $workspace,
    private readonly OrganizationRoles $roles,
  ) {
  }

  public static function getEntityFqcn(): string
  {
    return UrlRule::class;
  }

  public function configureCrud(Crud $crud): Crud
  {
    return $crud
      ->setEntityLabelInSingular('url_rule.singular')
      ->setEntityLabelInPlural('url_rule.title')
      ->setHelp(Crud::PAGE_INDEX, $this->trans('url_rule.intro').' '.$this->trans('url_rule.effect'))
      ->setSearchFields(['value', 'reason', 'organization.name', 'team.name'])
      ->setDefaultSort(['createdAt' => 'DESC', 'id' => 'DESC']);
  }

  public function index(AdminContext $context): KeyValueStore|Response
  {
    if (!$this->currentUser()->isAdministrator() && $this->seen()['organizations'] === []) {
      throw $this->createNotFoundException();
    }

    return parent::index($context);
  }

  public function new(AdminContext $context): KeyValueStore|Response
  {
    if (!$this->managesSome()) {
      throw $this->createNotFoundException();
    }

    return parent::new($context);
  }

  public function detail(AdminContext $context): KeyValueStore|Response
  {
    $rule = $context->getEntity()->getInstance();
    if (!$rule instanceof UrlRule || !$this->sees($rule)) {
      throw $this->createNotFoundException();
    }

    return parent::detail($context);
  }

  public function edit(AdminContext $context): KeyValueStore|Response
  {
    // Before the form changes who it is for.
    $this->requireManaged($context->getEntity()->getInstance());

    return parent::edit($context);
  }

  public function delete(AdminContext $context): KeyValueStore|Response
  {
    $this->requireManaged($context->getEntity()->getInstance());

    return parent::delete($context);
  }

  public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
  {
    $query = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);
    if (!$this->currentUser()->isAdministrator()) {
      // The same rule as sees().
      $query->andWhere('entity.organization IN (:whole) OR entity.team IN (:teams) OR (entity.team IS NULL AND entity.organization IN (:organizations))');
      foreach ($this->seen() as $name => $entities) {
        $query->setParameter($name, $entities);
      }
    }

    return $query;
  }

  public function createEntity(string $entityFqcn): UrlRule
  {
    $rule = (new UrlRule())->setCreatedBy($this->currentUser());
    $asked = $this->targets()[(string) $this->getContext()?->getRequest()->query->getString('scope')] ?? null;
    if ($asked !== null) {
      return $rule->applyTo($asked['target']);
    }
    if ($this->currentUser()->isAdministrator()) {
      return $rule;
    }
    $current = $this->workspace->organization();
    $organizations = $this->organizations();

    return $rule->applyTo(in_array($current, $organizations, true) ? $current : $organizations[0] ?? null);
  }

  public function configureFilters(Filters $filters): Filters
  {
    // Organizations and groups are outside the capture_access filter: only the user's.
    $seen = $this->seen();
    $restrict = fn (QueryBuilder $query, string $condition, array $parameters): QueryBuilder => $this->currentUser()->isAdministrator()
      ? $query
      : array_reduce(array_keys($parameters), static fn (QueryBuilder $query, string $name): QueryBuilder => $query->setParameter($name, $parameters[$name]), $query->andWhere($condition));

    return $filters
      ->add(TextFilter::new('value', 'url_rule.value'))
      ->add(ChoiceFilter::new('kind', 'url_rule.kind')->setTranslatableChoices($this->kinds()))
      ->add(EntityFilter::new('organization', 'field.organization')
        ->setFormTypeOption('value_type_options.query_builder', static fn (OrganizationRepository $organizations): QueryBuilder => $restrict($organizations->createQueryBuilder('organization'), 'organization IN (:seen)', ['seen' => $seen['organizations']])->orderBy('organization.name'))
        ->setFormTypeOption('value_type_options.choice_label', 'name'))
      ->add(EntityFilter::new('team', 'field.team')
        ->setFormTypeOption('value_type_options.query_builder', static fn (EntityRepository $teams): QueryBuilder => $restrict($teams->createQueryBuilder('team')->join('team.organization', 'team_organization'), 'team IN (:seen) OR team_organization IN (:whole)', ['seen' => $seen['teams'], 'whole' => $seen['whole']])
          ->orderBy('team_organization.name')->addOrderBy('team.name'))
        ->setFormTypeOption('value_type_options.choice_label', static fn (Team $team): string => $team->getOrganization()->getName().' › '.$team->getName()))
      ->add(TextFilter::new('reason', 'url_rule.reason_column'));
  }

  /** To read only, but for those who manage the rule. */
  public function configureActions(Actions $actions): Actions
  {
    $actions = parent::configureActions($actions);
    $managed = fn (UrlRule $rule): bool => $rule->isManagedBy($this->currentUser());
    foreach ([Crud::PAGE_INDEX, Crud::PAGE_DETAIL] as $page) {
      foreach ([Action::EDIT, Action::DELETE] as $name) {
        $actions->update($page, $name, static fn (Action $action): Action => $action->displayIf($managed));
      }
    }
    if (!$this->managesSome()) {
      $actions->disable(Action::NEW);
    }
    // A selection never mixes rules to delete and rules to read.
    if (!$this->currentUser()->isAdministrator() && count($this->seen()['organizations']) !== count($this->organizations())) {
      $actions->disable(Action::BATCH_DELETE);
    }

    return $actions;
  }

  public function configureFields(string $pageName): iterable
  {
    $administrator = $this->currentUser()->isAdministrator();
    yield ChoiceField::new('kind', 'url_rule.kind')
      ->setTranslatableChoices($this->kinds())
      ->renderAsBadges(array_fill_keys(UrlBlocklist::KINDS, 'secondary'))
      ->setRequired(true)
      ->setColumns(3);
    yield TextField::new('value', 'url_rule.value')
      ->setHelp(implode('<br>', [
        ...array_map(fn (string $kind): string => '<strong>'.$this->trans("url_rule.kinds.$kind").'</strong> — '.$this->trans("url_rule.help.$kind"), UrlBlocklist::KINDS),
        $this->trans('url_rule.help_same'),
      ]))
      ->setFormTypeOption('empty_data', '')
      ->setFormTypeOption('attr', ['placeholder' => 'example.com', 'maxlength' => UrlBlocklist::MAX_LENGTH, 'spellcheck' => 'false', 'autocapitalize' => 'off'])
      ->setColumns(9);
    if ($pageName === Crud::PAGE_NEW || $pageName === Crud::PAGE_EDIT) {
      $targets = $this->targets();
      yield ChoiceField::new('scope', 'url_rule.scope')
        ->setTranslatableChoices(array_map(static fn (array $target): string => $target['label'], $targets))
        ->setHelp($administrator ? 'url_rule.scope_help_everyone' : 'url_rule.scope_help')
        ->setRequired(true)
        ->setFormTypeOptions([
          'getter' => static fn (UrlRule $rule): string => self::scope($rule),
          // The choices are the user's: any other value is refused by the form.
          'setter' => static function (UrlRule $rule, ?string $scope) use ($targets): void {
            if (isset($targets[(string) $scope])) {
              $rule->applyTo($targets[(string) $scope]['target']);
            }
          },
          'placeholder' => false,
        ])
        ->setColumns(6);
    }
    yield AssociationField::new('organization', 'field.organization')
      ->formatValue(fn (mixed $value, ?UrlRule $rule): string => $rule?->getOrganization()?->getName() ?? $this->trans('url_rule.everyone'))
      ->hideOnForm();
    yield AssociationField::new('team', 'field.team')
      ->formatValue(fn (mixed $value, ?UrlRule $rule): string => $rule?->getTeam()?->getName() ?? $this->trans('url_rule.all_teams'))
      ->hideOnForm();
    yield TextField::new('reason', $pageName === Crud::PAGE_NEW || $pageName === Crud::PAGE_EDIT ? 'url_rule.reason' : 'url_rule.reason_column')
      ->setHelp('url_rule.reason_help')
      ->setRequired(false)
      ->setColumns(6);
    yield AssociationField::new('createdBy', 'url_rule.author')
      ->formatValue(fn (mixed $value, ?UrlRule $rule): ?string => $this->author($rule))
      ->hideOnForm();
    yield DateTimeField::new('createdAt', 'field.created_at')->hideOnForm();
  }

  public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
  {
    $this->requireManaged($entityInstance);
    parent::persistEntity($entityManager, $entityInstance);
    $this->record(AuditLog::URL_RULE_ADDED, $entityInstance);
  }

  public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
  {
    $this->requireManaged($entityInstance);
    parent::updateEntity($entityManager, $entityInstance);
    $this->record(AuditLog::URL_RULE_UPDATED, $entityInstance);
  }

  /** Also for each rule of a selection. */
  public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
  {
    $this->requireManaged($entityInstance);
    $id = $entityInstance->getId();
    parent::deleteEntity($entityManager, $entityInstance);
    $this->record(AuditLog::URL_RULE_REMOVED, $entityInstance, $id);
  }

  private function record(string $action, UrlRule $rule, ?int $id = null): void
  {
    $this->audit->record($action, 'url_rule', $id ?? $rule->getId(), implode(' · ', array_filter([$rule->getValue(), $rule->getTeam()?->getName()])), $rule->getOrganization());
  }

  /** @return array<string, string> */
  private function kinds(): array
  {
    return array_combine(UrlBlocklist::KINDS, array_map(fn (string $kind): string => $this->trans("url_rule.kinds.$kind"), UrlBlocklist::KINDS));
  }

  /**
   * Who a rule of the user can be for, by the value the form sends.
   *
   * @return array<string, array{label: string, target: Organization|Team|null}>
   */
  private function targets(): array
  {
    $targets = $this->currentUser()->isAdministrator() ? [self::EVERYONE => ['label' => $this->trans('url_rule.everyone'), 'target' => null]] : [];
    foreach ($this->organizations() as $organization) {
      $targets['organization-'.$organization->getUuid()] = ['label' => $organization->getName().' — '.$this->trans('url_rule.whole_organization'), 'target' => $organization];
      foreach ($organization->getTeams() as $team) {
        $targets['team-'.$team->getUuid()] = ['label' => $organization->getName().' › '.$team->getName(), 'target' => $team];
      }
    }

    return $targets;
  }

  private static function scope(UrlRule $rule): string
  {
    return match (true) {
      $rule->getTeam() !== null => 'team-'.$rule->getTeam()->getUuid(),
      $rule->getOrganization() !== null => 'organization-'.$rule->getOrganization()->getUuid(),
      default => self::EVERYONE,
    };
  }

  /** @return list<Organization> */
  private function organizations(): array
  {
    return $this->organizations ??= $this->organizationRepository->blockableBy($this->currentUser());
  }

  private function managesSome(): bool
  {
    return $this->currentUser()->isAdministrator() || $this->organizations() !== [];
  }

  /**
   * What someone who is not an application administrator reads: every rule of the organizations they manage
   * (whole), the organization's own rules in all of theirs (organizations), those of their groups (teams).
   *
   * @return array{whole: list<Organization>, organizations: list<Organization>, teams: list<Team>}
   */
  private function seen(): array
  {
    if ($this->seen === null) {
      $user = $this->currentUser();
      $this->seen = ['whole' => [], 'organizations' => $user->isAdministrator() ? [] : $this->organizationRepository->participatedBy($user), 'teams' => []];
      foreach ($this->seen['organizations'] as $organization) {
        if ($this->roles->manages($user, $organization)) {
          $this->seen['whole'][] = $organization;
          continue;
        }
        foreach ($organization->getTeams() as $team) {
          if ($team->getMembers()->contains($user)) {
            $this->seen['teams'][] = $team;
          }
        }
      }
    }

    return $this->seen;
  }

  private function sees(UrlRule $rule): bool
  {
    $seen = $this->seen();

    return $this->currentUser()->isAdministrator()
      || in_array($rule->getOrganization(), $seen['whole'], true)
      || ($rule->getTeam() === null ? in_array($rule->getOrganization(), $seen['organizations'], true) : in_array($rule->getTeam(), $seen['teams'], true));
  }

  /** An application administrator's address is not for everyone, like on tags. */
  private function author(?UrlRule $rule): ?string
  {
    $author = $rule?->getCreatedBy();
    if ($author === null || !$author->isAdministrator() || $this->currentUser()->isAdministrator() || $rule->getOrganization()?->isManagedBy($author) === true) {
      return $author?->getUserIdentifier();
    }

    return $this->trans('tag.administrator');
  }

  private function requireManaged(mixed $rule): void
  {
    if (!$rule instanceof UrlRule || !$rule->isManagedBy($this->currentUser())) {
      throw $this->createNotFoundException();
    }
  }

  private function currentUser(): User
  {
    $user = $this->getUser();
    \assert($user instanceof User);

    return $user;
  }
}
