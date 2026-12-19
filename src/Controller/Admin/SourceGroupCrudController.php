<?php

namespace App\Controller\Admin;

use App\Entity\SourceGroup;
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

        return parent::configureActions($actions)
            ->add(Crud::PAGE_DETAIL, $sources)
            ->add(Crud::PAGE_DETAIL, $captures)
            ->add(Crud::PAGE_INDEX, $sources)
            ->add(Crud::PAGE_INDEX, $captures);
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
        ];
    }
}
