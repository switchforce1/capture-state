<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use Symfony\Component\Form\FormView;

/**
 * Gives the list page its filters form, shown above the table instead of in
 * EasyAdmin's modal (templates/bundles/EasyAdminBundle/crud/index.html.twig).
 * A controller with its own configureResponseParameters() calls
 * addInlineFilters() from it.
 */
trait InlineFilters
{
  public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
  {
    return $this->addInlineFilters($responseParameters);
  }

  private function addInlineFilters(KeyValueStore $responseParameters): KeyValueStore
  {
    // renderFilters() calls configureResponseParameters() again, without a page name.
    if ($responseParameters->get('pageName') === Crud::PAGE_INDEX) {
      $filterParameters = $this->renderFilters($this->getContext());
      $responseParameters->set('inline_filters_form', $this->withOptionalValues($filterParameters->get('filters_form')->createView()));
      $responseParameters->set('inline_filters_query', $filterParameters->get('form_action_query_string_as_array'));
    }

    return $responseParameters;
  }

  /**
   * All the filters are on screen at once, unlike in EasyAdmin's modal where
   * each one is ticked first. Lists therefore need an empty choice: otherwise
   * the browser selects the first value of every unused filter.
   */
  private function withOptionalValues(FormView $form): FormView
  {
    foreach ($form as $filter) {
      $value = $filter['value'] ?? null;
      if ($value === null) {
        continue;
      }
      $value->vars['required'] = false;
      if (($value->vars['choices'] ?? null) !== null && !$value->vars['multiple'] && !$value->vars['expanded']) {
        $value->vars['placeholder'] ??= '';
      }
    }

    return $form;
  }
}
