<?php

declare(strict_types=1);

namespace App\Form;

use App\Enum\MeterUnit;
use App\Enum\UtilityType;
use App\Form\Model\MeterFormModel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class MeterFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nazwa',
                'empty_data' => '',
                'attr' => ['class' => 'form-control'],
                'label_attr' => ['class' => 'form-label'],
            ])
            ->add('utilityType', ChoiceType::class, [
                'label' => 'Medium',
                'choices' => UtilityType::cases(),
                'choice_label' => static fn (UtilityType $type): string => $type->label(),
                'choice_value' => static fn (?UtilityType $type): string => $type?->value ?? '',
                'attr' => ['class' => 'form-select'],
                'label_attr' => ['class' => 'form-label'],
            ])
            ->add('serialNumber', TextType::class, [
                'label' => 'Numer seryjny',
                'required' => false,
                'attr' => ['class' => 'form-control'],
                'label_attr' => ['class' => 'form-label'],
            ]);

        if ($options['include_initial_register']) {
            $builder
                ->add('unit', ChoiceType::class, [
                    'label' => 'Jednostka pierwszego rejestru',
                    'choices' => MeterUnit::cases(),
                    'choice_label' => static fn (MeterUnit $unit): string => $unit->value,
                    'choice_value' => static fn (?MeterUnit $unit): string => $unit?->value ?? '',
                    'attr' => ['class' => 'form-select'],
                    'label_attr' => ['class' => 'form-label'],
                ])
                ->add('isHiddenInConsumption', CheckboxType::class, [
                    'label' => 'Ukryty w zużyciu',
                    'required' => false,
                    'attr' => ['class' => 'form-check-input', 'role' => 'switch'],
                    'label_attr' => ['class' => 'form-check-label'],
                ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => MeterFormModel::class,
            'include_initial_register' => false,
        ]);

        $resolver->setAllowedTypes('include_initial_register', 'bool');
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
