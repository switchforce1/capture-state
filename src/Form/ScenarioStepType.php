<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\ScenarioStep;
use App\Entity\Source;
use App\Entity\WebJourney;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use App\Scenario\StepExtractions;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One step of a scenario: a journey to test or a source to capture. The field
 * its kind does not use is hidden by assets/js/admin/scenario.js. The choices
 * are read through the capture_access filter: only accessible journeys and sources.
 */
final class ScenarioStepType extends AbstractType
{
  public function __construct(private readonly TranslatorInterface $translator)
  {
  }

  public function buildForm(FormBuilderInterface $builder, array $options): void
  {
    $builder
      ->add('kind', ChoiceType::class, [
        'label' => 'scenario.field.step_kind',
        'choices' => [
          'scenario.kind.journey' => ScenarioStep::KIND_JOURNEY,
          'scenario.kind.capture' => ScenarioStep::KIND_CAPTURE,
        ],
        'expanded' => true,
        'row_attr' => ['class' => 'cs-scenario-kind'],
      ])
      ->add('journey', EntityType::class, [
        'label' => 'scenario.field.journey',
        'class' => WebJourney::class,
        'required' => false,
        'placeholder' => 'scenario.journey_placeholder',
        'query_builder' => static fn (EntityRepository $journeys): QueryBuilder => $journeys->createQueryBuilder('journey')
          ->addSelect('source')
          ->join('journey.source', 'source')
          ->orderBy('journey.name', 'ASC'),
        'choice_label' => static fn (WebJourney $journey): string => sprintf('%s · %s', $journey->getName(), $journey->getSource()?->getLabel()),
        'row_attr' => ['data-scenario-for' => ScenarioStep::KIND_JOURNEY],
      ])
      ->add('source', EntityType::class, [
        'label' => 'scenario.field.source',
        'class' => Source::class,
        'required' => false,
        'placeholder' => 'scenario.source_placeholder',
        'query_builder' => static fn (EntityRepository $sources): QueryBuilder => $sources->createQueryBuilder('source')
          ->orderBy('source.label', 'ASC'),
        'choice_label' => static fn (Source $source): string => sprintf('%s · %s', $source->getLabel(), $source->getType()->label()),
        'row_attr' => ['data-scenario-for' => ScenarioStep::KIND_CAPTURE],
      ])
      ->add('name', TextType::class, [
        'label' => 'scenario.field.step_name',
        'required' => false,
        'help' => 'scenario.field.step_name_help',
        'attr' => ['placeholder' => 'login', 'pattern' => StepExtractions::NAME_PATTERN, 'maxlength' => 24, 'spellcheck' => 'false', 'autocomplete' => 'off'],
        'row_attr' => ['class' => 'cs-scenario-step-name'],
      ])
      ->add('extractionsText', TextareaType::class, [
        'label' => 'scenario.field.extractions',
        'required' => false,
        'empty_data' => '',
        'help' => 'scenario.field.extractions_help',
        // The origins of each kind, shown by assets/js/admin/scenario.js like the fields.
        'help_translation_parameters' => ['origins' => implode('', array_map(
          fn (string $kind): string => sprintf('<span data-scenario-for="%s">%s</span>', $kind, $this->translator->trans('scenario.field.extractions_help_'.$kind)),
          ScenarioStep::KINDS,
        ))],
        // Examples, set by kind by assets/js/admin/scenario.js: code, not translated.
        'attr' => [
          'rows' => 2,
          'spellcheck' => 'false',
          'class' => 'font-monospace',
          'data-cs-extractions' => '',
          'data-placeholder-capture' => "token = data.access_token\nlocation = header:Location",
          'data-placeholder-journey' => "token = text:#token\nlink = attr:a.next@href",
        ],
        'row_attr' => ['class' => 'cs-scenario-extractions'],
      ]);
  }

  public function configureOptions(OptionsResolver $resolver): void
  {
    $resolver->setDefaults([
      'data_class' => ScenarioStep::class,
      'empty_data' => static fn (): ScenarioStep => new ScenarioStep(),
    ]);
  }
}
