<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Form\Type\ComparisonType;

/**
 * Builds the query parameters of an EasyAdmin index page filtered on one
 * association, by its UUID, so a detail page can link to its related records.
 */
final class RelatedListLink
{
  /**
   * @return array{filters: array<string, array{comparison: string, value: string|null}>}
   */
  public static function filter(string $property, ?string $uuid): array
  {
    return ['filters' => [$property => ['comparison' => ComparisonType::EQ, 'value' => $uuid]]];
  }
}
