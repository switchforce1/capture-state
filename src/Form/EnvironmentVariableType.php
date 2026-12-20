<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Environment;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A variable of an environment: its name, its value and whether it is a secret.
 * A saved secret comes back without its value; left empty, it is kept.
 */
final class EnvironmentVariableType extends AbstractType
{
  public function buildForm(FormBuilderInterface $builder, array $options): void
  {
    $builder
      ->add('name', TextType::class, [
        'label' => 'environment.variable_name',
        'attr' => ['placeholder' => 'baseUrl', 'pattern' => Environment::NAME_PATTERN, 'spellcheck' => 'false', 'autocomplete' => 'off'],
      ])
      ->add('value', TextType::class, [
        'label' => 'environment.variable_value',
        'required' => false,
        'empty_data' => '',
        'attr' => ['placeholder' => 'https://staging.example.com', 'autocomplete' => 'off', 'spellcheck' => 'false'],
      ])
      ->add('secret', CheckboxType::class, [
        'label' => 'environment.variable_secret',
        'required' => false,
      ]);
    // A saved secret: an empty password-like field, which keeps it.
    $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event): void {
      $data = $event->getData();
      if (is_array($data) && ($data['secret'] ?? false)) {
        $event->getForm()->add('value', TextType::class, [
          'label' => 'environment.variable_value',
          'required' => false,
          'empty_data' => '',
          'attr' => ['placeholder' => 'environment.secret_kept', 'autocomplete' => 'off', 'class' => 'cs-secret-value'],
        ]);
      }
    });
  }

  public function configureOptions(OptionsResolver $resolver): void
  {
    $resolver->setDefaults(['data_class' => null]);
  }
}
