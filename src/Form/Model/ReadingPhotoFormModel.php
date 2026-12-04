<?php

declare(strict_types=1);

namespace App\Form\Model;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class ReadingPhotoFormModel
{
    #[Assert\NotNull(message: 'Dodaj zdjęcie licznika.')]
    #[Assert\Image(mimeTypesMessage: 'Plik musi być obrazem.')]
    public ?UploadedFile $photo = null;

    public string $cropLeft = '0';

    public string $cropTop = '0';

    public string $cropWidth = '10000';

    public string $cropHeight = '10000';

    #[Assert\Callback]
    public function validateCrop(ExecutionContextInterface $context): void
    {
        if ($this->cropLeft === '0' && $this->cropTop === '0' && $this->cropWidth === '10000' && $this->cropHeight === '10000') {
            $context->buildViolation('Zaznacz obszar cyfr na zdjęciu.')
                ->atPath('photo')
                ->addViolation();
        }
    }
}
