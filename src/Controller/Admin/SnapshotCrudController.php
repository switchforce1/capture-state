<?php

namespace App\Controller\Admin;

use App\Entity\Snapshot;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

class SnapshotCrudController extends AbstractCrudController
{
    use InlineFilters;

    public static function getEntityFqcn(): string
    {
        return Snapshot::class;
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->disable(Action::NEW, Action::EDIT);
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
                IntegerField::new('statusCode', 'field.http_status')->setNumberFormat('%d'),
                Field::new('checkResults', 'field.snapshot_checks')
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
                DateTimeField::new('createdAt', 'field.captured_at'),
                DateTimeField::new('updatedAt', 'field.updated_at'),
            ];
        }
        return [];
    }
}
