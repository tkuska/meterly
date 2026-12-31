<?php

declare(strict_types=1);

namespace App\Form;

use App\Form\Model\ReadingPhotoFormModel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotNull;

final class ReadingPhotoFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if (!$options['edit_existing']) {
            $builder->add('photo', FileType::class, [
                'label' => 'Zdjęcie',
                'required' => true,
                'constraints' => [new NotNull(message: 'Dodaj zdjęcie licznika.')],
                'attr' => [
                    'class' => 'form-control',
                    'accept' => 'image/*',
                    'capture' => 'environment',
                ],
                'label_attr' => ['class' => 'form-label'],
            ]);
        }

        $builder
            ->add('cropLeft', HiddenType::class, [
                'empty_data' => '0',
                'attr' => ['data-photo-crop-input' => 'left'],
            ])
            ->add('cropTop', HiddenType::class, [
                'empty_data' => '0',
                'attr' => ['data-photo-crop-input' => 'top'],
            ])
            ->add('cropWidth', HiddenType::class, [
                'empty_data' => '0',
                'attr' => ['data-photo-crop-input' => 'width'],
            ])
            ->add('cropHeight', HiddenType::class, [
                'empty_data' => '0',
                'attr' => ['data-photo-crop-input' => 'height'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ReadingPhotoFormModel::class,
            'edit_existing' => false,
        ]);
        $resolver->setAllowedTypes('edit_existing', 'bool');
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
