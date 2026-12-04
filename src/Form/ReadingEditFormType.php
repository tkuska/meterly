<?php

declare(strict_types=1);

namespace App\Form;

use App\Form\Model\ReadingEditFormModel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class ReadingEditFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('confirmedValue', TextType::class, [
                'label' => 'Stan licznika',
                'empty_data' => '',
                'attr' => [
                    'class' => 'form-control',
                    'inputmode' => 'decimal',
                    'pattern' => '[0-9]+([,.][0-9]{1,6})?',
                    'title' => 'Podaj liczbę, np. 1474 albo 1474,125',
                ],
                'label_attr' => ['class' => 'form-label'],
            ])
            ->add('measuredAt', DateTimeType::class, [
                'label' => 'Data pomiaru',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'html5' => true,
                'attr' => ['class' => 'form-control'],
                'label_attr' => ['class' => 'form-label'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ReadingEditFormModel::class,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
