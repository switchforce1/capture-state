<?php

declare(strict_types=1);

namespace App\Form;

use App\Builder\CronExpressionBuilder;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\DataMapperInterface;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Range;

/**
 * Edits a cron expression as a plain frequency ("every day at 08:00"), with the
 * raw expression kept as an advanced choice. The fields of the other
 * frequencies are hidden by assets/js/admin/schedule.js.
 */
final class CronFrequencyType extends AbstractType implements DataMapperInterface
{
  public function buildForm(FormBuilderInterface $builder, array $options): void
  {
    $modes = array_combine(
      array_map(static fn (string $mode): string => 'schedule.mode.'.$mode, CronExpressionBuilder::MODES),
      CronExpressionBuilder::MODES,
    );
    $weekdays = [];
    foreach ([1, 2, 3, 4, 5, 6, 0] as $day) {
      $weekdays['schedule.weekday.'.$day] = $day;
    }
    $monthDays = array_combine(range(1, 28), array_map(strval(...), range(1, 28))) + ['schedule.last_day_of_month' => 'L'];

    $builder
      ->add('mode', ChoiceType::class, ['label' => 'schedule.form.mode', 'choices' => $modes])
      ->add('minute', IntegerType::class, [
        'label' => 'schedule.form.minute',
        'required' => false,
        'attr' => ['min' => 0, 'max' => 59],
        'constraints' => [new Range(min: 0, max: 59)],
      ])
      ->add('weekday', ChoiceType::class, ['label' => 'schedule.form.weekday', 'choices' => $weekdays])
      ->add('monthDay', ChoiceType::class, ['label' => 'schedule.form.month_day', 'choices' => $monthDays])
      ->add('time', TimeType::class, [
        'label' => 'schedule.form.time',
        'required' => false,
        'input' => 'string',
        'input_format' => 'H:i',
        'widget' => 'single_text',
      ])
      ->add('expression', TextType::class, [
        'label' => 'schedule.form.expression',
        'required' => false,
        'help' => 'field.schedule_cron_help',
      ])
      ->setDataMapper($this);
  }

  public function configureOptions(OptionsResolver $resolver): void
  {
    $resolver->setDefaults(['error_bubbling' => false, 'empty_data' => '', 'translation_domain' => 'messages']);
  }

  public function getBlockPrefix(): string
  {
    return 'cron_frequency';
  }

  public function mapDataToForms(mixed $viewData, \Traversable $forms): void
  {
    $values = CronExpressionBuilder::parse((string) $viewData);
    foreach ($forms as $name => $form) {
      /** @var FormInterface $form */
      $form->setData($values[$name]);
    }
  }

  public function mapFormsToData(\Traversable $forms, mixed &$viewData): void
  {
    $viewData = CronExpressionBuilder::build(array_map(
      static fn (FormInterface $form): mixed => $form->getData(),
      iterator_to_array($forms),
    ));
  }
}
