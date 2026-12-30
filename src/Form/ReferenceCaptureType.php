<?php

declare(strict_types=1);

namespace App\Form;

use App\Builder\ReferenceCaptureLister;
use App\Entity\Snapshot;
use App\Entity\SourceGroupSnapshot;
use App\Identifier\Uuids;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Picks a capture by its UUID. The list is loaded by assets/js/admin/schedule.js
 * for the chosen collection or source, since there can be thousands of captures;
 * only the current one is rendered with the page.
 */
final class ReferenceCaptureType extends AbstractType
{
  public function __construct(
    private readonly EntityManagerInterface $entityManager,
    private readonly ReferenceCaptureLister $references,
    private readonly TranslatorInterface $translator,
  ) {
  }

  public function buildForm(FormBuilderInterface $builder, array $options): void
  {
    $builder->addModelTransformer(new CallbackTransformer(
      static fn (SourceGroupSnapshot|Snapshot|null $capture): string => (string) $capture?->getUuid(),
      function (?string $uuid) use ($options): SourceGroupSnapshot|Snapshot|null {
        if ($uuid === null || $uuid === '') {
          return null;
        }
        // A query, unlike find(), always goes through the capture_access filter.
        $capture = $this->entityManager->getRepository($options['capture_class'])->findOneBy(['uuid' => Uuids::valid($uuid)]);

        return $capture ?? throw new TransformationFailedException('Unknown capture.');
      },
    ));
  }

  public function buildView(FormView $view, FormInterface $form, array $options): void
  {
    $capture = $form->isSynchronized() ? $form->getData() : null;
    $view->vars['current_label'] = $capture === null ? null : $this->references->label($capture);
  }

  public function configureOptions(OptionsResolver $resolver): void
  {
    $resolver->setRequired('capture_class');
    $resolver->setAllowedValues('capture_class', [SourceGroupSnapshot::class, Snapshot::class]);
    // Translated here: forms look up this message in the "validators" domain.
    $resolver->setDefaults(['required' => false, 'invalid_message' => $this->translator->trans('error.schedule_reference_mismatch')]);
  }

  public function getParent(): string
  {
    return TextType::class;
  }

  public function getBlockPrefix(): string
  {
    return 'reference_capture';
  }
}
