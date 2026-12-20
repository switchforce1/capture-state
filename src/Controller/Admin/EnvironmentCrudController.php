<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Environment;
use App\Entity\SourceGroup;
use App\Form\EnvironmentVariableType;
use App\Translation\TranslatesMessages;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;

/**
 * Environments of the collections (dev, staging, prod) and their variables, see
 * Environment. Reached through their collection, like its sources; secrets are
 * written here and never shown again.
 */
class EnvironmentCrudController extends AbstractCrudController
{
  use InlineFilters;
  use TranslatesMessages;

  public static function getEntityFqcn(): string
  {
    return Environment::class;
  }

  public function configureCrud(Crud $crud): Crud
  {
    return $crud
      ->setEntityLabelInSingular('environment.entity.singular')
      ->setEntityLabelInPlural('environment.entity.plural')
      ->setDefaultSort(['sourceGroup' => 'ASC', 'position' => 'ASC', 'name' => 'ASC']);
  }

  /** From a collection's page, the new environment belongs to it. */
  public function createEntity(string $entityFqcn): Environment
  {
    $environment = new Environment();
    $id = $this->getContext()?->getRequest()->query->getInt('sourceGroup');
    if ($id > 0) {
      // A query, unlike find(), always goes through the capture_access filter.
      $group = $this->container->get('doctrine')->getRepository(SourceGroup::class)->findOneBy(['id' => $id]);
      $environment->setSourceGroup($group)->setPosition($group === null ? 0 : $group->getEnvironments()->count());
    }

    return $environment;
  }

  public function configureFilters(Filters $filters): Filters
  {
    return $filters
      ->add(EntityFilter::new('sourceGroup', 'field.source_group'))
      ->add(TextFilter::new('name', 'field.name'));
  }

  public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
  {
    return $this->addInlineFilters($responseParameters);
  }

  public function configureFields(string $pageName): iterable
  {
    yield AssociationField::new('sourceGroup', 'field.source_group')
      ->setRequired(true)
      ->setColumns(6);
    yield TextField::new('name', 'field.name')
      ->setHelp('environment.name_help')
      ->setFormTypeOption('attr', ['placeholder' => 'staging', 'maxlength' => 50])
      ->setColumns(4);
    yield IntegerField::new('position', 'environment.position')
      ->setHelp('environment.position_help')
      ->setFormTypeOption('attr', ['min' => 0, 'max' => 999])
      ->setColumns(2)
      ->hideOnIndex();
    yield CollectionField::new('variableEntries', 'environment.variables')
      ->setEntryType(EnvironmentVariableType::class)
      ->setEntryIsComplex()
      ->renderExpanded()
      ->setEntryToStringMethod(fn (mixed $entry): string => is_array($entry) && ($entry['name'] ?? '') !== ''
        ? (string) $entry['name']
        : $this->trans('environment.new_variable'))
      ->setHelp('environment.variables_help')
      ->setFormTypeOption('error_bubbling', false)
      ->onlyOnForms()
      ->setColumns(12);
    // Names and plain values only: a secret's value never leaves the server.
    yield Field::new('variables', 'environment.variables')
      ->setTemplatePath('admin/field/environment_variables.html.twig')
      ->hideOnForm();
    yield DateTimeField::new('updatedAt', 'field.updated_at')->hideOnForm();
  }
}
