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
        if (!ctype_digit($this->cropLeft) || !ctype_digit($this->cropTop)
            || !ctype_digit($this->cropWidth) || !ctype_digit($this->cropHeight)
            || (int) $this->cropWidth < 1 || (int) $this->cropHeight < 1
            || (int) $this->cropLeft + (int) $this->cropWidth > 10000
            || (int) $this->cropTop + (int) $this->cropHeight > 10000
        ) {
            $context->buildViolation('Zaznacz obszar cyfr na zdjęciu.')
                ->atPath('photo')
                ->addViolation();
        }
    }
}
