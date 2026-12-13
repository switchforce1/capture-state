<?php

declare(strict_types=1);

namespace App\Form;

use App\Check\CheckRule;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * One verification of a schedule, see App\Check\CheckRule. The fields its kind
 * or operator does not use are hidden by assets/js/admin/schedule.js.
 */
final class CheckRuleType extends AbstractType
{
  public function buildForm(FormBuilderInterface $builder, array $options): void
  {
    $operators = array_combine(
      array_map(static fn (string $operator): string => 'schedule.check.operator.'.$operator, CheckRule::OPERATORS),
      CheckRule::OPERATORS,
    );

    $builder
      ->add('kind', ChoiceType::class, [
        'label' => 'schedule.check.kind_label',
        'choices' => ['schedule.check.kind.path' => CheckRule::KIND_PATH, 'schedule.check.kind.ai' => CheckRule::KIND_AI],
        'expanded' => true,
        'row_attr' => ['class' => 'cs-check-kind'],
      ])
      ->add('path', TextType::class, [
        'label' => 'schedule.check.path',
        'required' => false,
        'help' => 'schedule.check.path_help',
        'attr' => ['placeholder' => 'data.items[0].status', 'maxlength' => CheckRule::MAX_LENGTH, 'spellcheck' => 'false'],
        'row_attr' => ['data-check-for' => CheckRule::KIND_PATH],
      ])
      ->add('operator', ChoiceType::class, [
        'label' => 'schedule.check.operator_label',
        'choices' => $operators,
        'required' => false,
        'placeholder' => false,
        'row_attr' => ['data-check-for' => CheckRule::KIND_PATH],
      ])
      ->add('value', TextareaType::class, [
        'label' => 'schedule.check.value',
        'required' => false,
        'attr' => ['rows' => 1, 'maxlength' => CheckRule::MAX_LENGTH],
        'row_attr' => ['data-check-value' => ''],
      ]);
  }

  public function configureOptions(OptionsResolver $resolver): void
  {
    $resolver->setDefaults([
      'data_class' => null,
      'empty_data' => ['kind' => CheckRule::KIND_PATH, 'operator' => 'exists'],
      'label' => false,
    ]);
  }

  public function getBlockPrefix(): string
  {
    return 'check_rule';
  }
}
