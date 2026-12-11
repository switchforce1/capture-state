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
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

class SnapshotCrudController extends AbstractCrudController
{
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
            ->setEntityLabelInSingular('Capture de source')
            ->setEntityLabelInPlural('Captures de sources')
            ->setDefaultSort(['createdAt' => 'DESC'])
            ->overrideTemplate('crud/detail', 'admin/snapshot/detail.html.twig')
            ->overrideTemplate('crud/edit', 'admin/snapshot/edit.html.twig');
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('source', 'Source'))
            ->add(EntityFilter::new('sourceGroupSnapshot', 'Capture de collection'))
            ->add(DateTimeFilter::new('createdAt', 'Date de capture'));
    }

    public function configureFields(string $pageName): iterable
    {
        if ($pageName === Crud::PAGE_INDEX) {
            return [
                TextField::new('uuid'),
                AssociationField::new('source'),
                AssociationField::new('sourceGroupSnapshot', 'Capture de collection'),
                DateTimeField::new('createdAt'),
                DateTimeField::new('updatedAt'),
            ];
        }
        if ($pageName == Crud::PAGE_DETAIL) {
            return [
                TextField::new('uuid'),
                AssociationField::new('source'),
                AssociationField::new('sourceGroupSnapshot', 'Capture de collection'),
                DateTimeField::new('createdAt'),
                DateTimeField::new('updatedAt'),
            ];
        }
        return [];
    }
}
