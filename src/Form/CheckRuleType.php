<?php

declare(strict_types=1);

namespace App\Form;

use App\Check\CheckRule;
use App\Check\JsonSchemaChecker;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * One verification of a schedule, see App\Check\CheckRule. The fields its kind,
 * target or operator does not use are hidden by assets/js/admin/schedule.js.
 * The connectors option lists the AI connectors of the schedule's owner, label => id.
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
        'choices' => [
          'schedule.check.kind.path' => CheckRule::KIND_PATH,
          'schedule.check.kind.schema' => CheckRule::KIND_SCHEMA,
          'schedule.check.kind.js' => CheckRule::KIND_JS,
          'schedule.check.kind.ai' => CheckRule::KIND_AI,
        ],
        'expanded' => true,
        'row_attr' => ['class' => 'cs-check-kind'],
      ])
      ->add('target', ChoiceType::class, [
        'label' => 'schedule.check.target_label',
        'choices' => [
          'schedule.check.target.content' => CheckRule::TARGET_CONTENT,
          'schedule.check.target.status' => CheckRule::TARGET_STATUS,
          'schedule.check.target.header' => CheckRule::TARGET_HEADER,
          'schedule.check.target.duration' => CheckRule::TARGET_DURATION,
          'schedule.check.target.size' => CheckRule::TARGET_SIZE,
        ],
        'required' => false,
        'placeholder' => false,
        'row_attr' => ['data-check-for' => CheckRule::KIND_PATH],
      ])
      ->add('path', TextType::class, [
        'label' => 'schedule.check.path',
        'required' => false,
        'help' => 'schedule.check.path_help',
        'attr' => ['placeholder' => 'data.items[0].status', 'maxlength' => CheckRule::MAX_LENGTH, 'spellcheck' => 'false'],
        'row_attr' => ['data-check-for' => CheckRule::KIND_PATH, 'data-check-path' => ''],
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
        // Shown for JavaScript and JSON Schema rules only, the script switches its text.
        'help' => 'schedule.check.js_help',
        'attr' => ['rows' => 1, 'maxlength' => JsonSchemaChecker::MAX_LENGTH, 'data-maxlength' => CheckRule::MAX_LENGTH, 'data-code-maxlength' => CheckRule::MAX_CODE_LENGTH, 'data-schema-maxlength' => JsonSchemaChecker::MAX_LENGTH, 'spellcheck' => 'false'],
        'row_attr' => ['data-check-value' => ''],
      ])
      ->add('connector', ChoiceType::class, [
        'label' => 'schedule.check.connector',
        'choices' => $options['connectors'],
        'choice_value' => static fn (?int $id): string => $options['connector_uuids'][$id] ?? '',
        'choice_translation_domain' => false,
        'required' => false,
        'placeholder' => 'schedule.check.connector_schedule',
        'help' => 'schedule.check.connector_help',
        'row_attr' => ['data-check-for' => CheckRule::KIND_AI],
      ]);
  }

  public function configureOptions(OptionsResolver $resolver): void
  {
    $resolver->setDefaults([
      'data_class' => null,
      'empty_data' => ['kind' => CheckRule::KIND_PATH, 'target' => CheckRule::TARGET_CONTENT, 'operator' => 'exists'],
      'label' => false,
      // Label => id, and the UUID of each id, which the page carries.
      'connectors' => [],
      'connector_uuids' => [],
    ]);
    $resolver->setAllowedTypes('connectors', 'array');
    $resolver->setAllowedTypes('connector_uuids', 'array');
  }

  public function getBlockPrefix(): string
  {
    return 'check_rule';
  }
}
