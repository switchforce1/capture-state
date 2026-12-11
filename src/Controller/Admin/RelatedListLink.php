<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Form\Type\ComparisonType;

/**
 * Builds the query parameters of an EasyAdmin index page filtered on one
 * association, so a detail page can link to its related records.
 */
final class RelatedListLink
{
  /**
   * @return array{filters: array<string, array{comparison: string, value: int|null}>}
   */
  public static function filter(string $property, ?int $id): array
  {
    return ['filters' => [$property => ['comparison' => ComparisonType::EQ, 'value' => $id]]];
  }
}
