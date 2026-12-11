<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class SourceHeaderType extends AbstractType
{
    /**
     * @var list<string>
     */
    private const SUGGESTED_HEADERS = [
        'Accept',
        'Accept-Language',
        'Authorization',
        'Cache-Control',
        'Content-Type',
        'If-Modified-Since',
        'If-None-Match',
        'User-Agent',
        'X-Api-Key',
        'X-Requested-With',
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('key', TextType::class, [
                'label' => 'field.header_name',
                'attr' => [
                    'list' => 'source-header-key-suggestions',
                    'placeholder' => 'field.header_name_placeholder',
                ],
            ])
            ->add('value', TextType::class, [
                'label' => 'field.header_value',
                'attr' => [
                    'placeholder' => 'field.header_value_placeholder',
                ],
            ]);
    }

    public function buildView(FormView $view, \Symfony\Component\Form\FormInterface $form, array $options): void
    {
        $view->vars['suggested_headers'] = self::SUGGESTED_HEADERS;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
        ]);
    }
}
