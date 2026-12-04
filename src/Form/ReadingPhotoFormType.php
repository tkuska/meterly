<?php

declare(strict_types=1);

namespace App\Form;

use App\Form\Model\ReadingPhotoFormModel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class ReadingPhotoFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('photo', FileType::class, [
                'label' => 'Zdjęcie',
                'required' => true,
                'attr' => [
                    'class' => 'form-control',
                    'accept' => 'image/*',
                    'capture' => 'environment',
                    'data-photo-crop-file' => '',
                ],
                'label_attr' => ['class' => 'form-label'],
            ])
            ->add('cropLeft', HiddenType::class, [
                'empty_data' => '0',
                'attr' => ['data-photo-crop-input' => 'left'],
            ])
            ->add('cropTop', HiddenType::class, [
                'empty_data' => '0',
                'attr' => ['data-photo-crop-input' => 'top'],
            ])
            ->add('cropWidth', HiddenType::class, [
                'empty_data' => '10000',
                'attr' => ['data-photo-crop-input' => 'width'],
            ])
            ->add('cropHeight', HiddenType::class, [
                'empty_data' => '10000',
                'attr' => ['data-photo-crop-input' => 'height'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ReadingPhotoFormModel::class,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
