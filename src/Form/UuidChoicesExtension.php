<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** The entities chosen in the forms and in the filters of the lists, whose values end in URLs, are named by UUID. */
final class UuidChoicesExtension extends AbstractTypeExtension
{
  public static function getExtendedTypes(): iterable
  {
    return [EntityType::class];
  }

  public function configureOptions(OptionsResolver $resolver): void
  {
    $resolver->setDefault('choice_value', 'uuid');
  }
}
