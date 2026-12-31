<?php

declare(strict_types=1);

namespace App\Form\Model;

use App\Entity\MeterPhoto;
use App\Service\Recognition\RecognitionCrop;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class ReadingPhotoFormModel
{
    #[Assert\Image(mimeTypesMessage: 'Plik musi być obrazem.')]
    public ?UploadedFile $photo = null;

    public string $cropLeft = '0';

    public string $cropTop = '0';

    public string $cropWidth = '10000';

    public string $cropHeight = '10000';

    public static function forEdit(MeterPhoto $photo): self
    {
        $model = new self();
        // Old upload crops are already baked into the only available source image.
        if ($photo->hasOriginalCrop()) {
            $model->cropLeft = (string) $photo->getRecognitionAreaLeft();
            $model->cropTop = (string) $photo->getRecognitionAreaTop();
            $model->cropWidth = (string) $photo->getRecognitionAreaWidth();
            $model->cropHeight = (string) $photo->getRecognitionAreaHeight();
        }

        return $model;
    }

    public function crop(): RecognitionCrop
    {
        return new RecognitionCrop((int) $this->cropLeft, (int) $this->cropTop, (int) $this->cropWidth, (int) $this->cropHeight);
    }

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
