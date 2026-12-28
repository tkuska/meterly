<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\MeterRegister;
use App\Enum\MeterUnit;
use App\Form\Model\CalculatedMeterFormModel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class CalculatedMeterFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $registerChoices = $options['register_choices'];

        $builder
            ->add('name', TextType::class, [
                'label' => 'Nazwa',
                'empty_data' => '',
                'attr' => ['class' => 'form-control'],
                'label_attr' => ['class' => 'form-label'],
            ])
            ->add('unit', ChoiceType::class, [
                'label' => 'Jednostka',
                'choices' => MeterUnit::cases(),
                'choice_label' => static fn (MeterUnit $unit): string => $unit->value,
                'choice_value' => static fn (?MeterUnit $unit): string => $unit?->value ?? '',
                'attr' => ['class' => 'form-select'],
                'label_attr' => ['class' => 'form-label'],
            ])
            ->add('scale', IntegerType::class, [
                'label' => 'Miejsca po przecinku',
                'attr' => ['class' => 'form-control', 'min' => 0, 'max' => 6],
                'label_attr' => ['class' => 'form-label'],
            ])
            ->add('isHiddenInConsumption', CheckboxType::class, [
                'label' => 'Ukryty w zużyciu',
                'required' => false,
                'attr' => ['class' => 'form-check-input', 'role' => 'switch'],
                'label_attr' => ['class' => 'form-check-label'],
            ]);

        if ($options['include_active']) {
            $builder->add('isActive', CheckboxType::class, [
                'label' => 'Aktywny',
                'required' => false,
                'attr' => ['class' => 'form-check-input', 'role' => 'switch'],
                'label_attr' => ['class' => 'form-check-label'],
            ]);
        }

        $builder
            ->add('positiveSourceIds', ChoiceType::class, [
                'label' => 'Źródła dodatnie',
                'choices' => $registerChoices,
                'choice_label' => $this->registerLabel(...),
                'choice_value' => static fn (?MeterRegister $register): string => $register?->getId() === null ? '' : (string) $register->getId(),
                'group_by' => static fn (MeterRegister $register): string => $register->getMeter()->getUtilityType()->label(),
                'multiple' => true,
                'required' => false,
                'attr' => ['class' => 'form-select', 'size' => 8],
                'label_attr' => ['class' => 'form-label'],
            ])
            ->add('negativeSourceIds', ChoiceType::class, [
                'label' => 'Źródła ujemne',
                'choices' => $registerChoices,
                'choice_label' => $this->registerLabel(...),
                'choice_value' => static fn (?MeterRegister $register): string => $register?->getId() === null ? '' : (string) $register->getId(),
                'group_by' => static fn (MeterRegister $register): string => $register->getMeter()->getUtilityType()->label(),
                'multiple' => true,
                'required' => false,
                'attr' => ['class' => 'form-select', 'size' => 8],
                'label_attr' => ['class' => 'form-label'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CalculatedMeterFormModel::class,
            'include_active' => false,
            'register_choices' => [],
        ]);

        $resolver->setAllowedTypes('include_active', 'bool');
        $resolver->setAllowedTypes('register_choices', 'array');
    }

    public function getBlockPrefix(): string
    {
        return '';
    }

    private function registerLabel(MeterRegister $register): string
    {
        return sprintf('%s / %s (%s)', $register->getMeter()->getName(), $register->getName(), $register->getUnit()->value);
    }
}
