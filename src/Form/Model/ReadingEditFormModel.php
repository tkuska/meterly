<?php

declare(strict_types=1);

namespace App\Form\Model;

use App\Entity\MeterReading;
use App\Service\DecimalArithmetic;
use Symfony\Component\Validator\Constraints as Assert;

final class ReadingEditFormModel
{
    #[Assert\NotBlank(message: 'Podaj poprawny stan licznika.')]
    #[Assert\Regex(pattern: '/^\d+([,.]\d{1,6})?$/', message: 'Podaj poprawny stan licznika.')]
    public string $confirmedValue = '';

    #[Assert\NotNull(message: 'Podaj datę pomiaru.')]
    public ?\DateTimeImmutable $measuredAt = null;

    public static function fromReading(MeterReading $reading, DecimalArithmetic $decimalArithmetic): self
    {
        $model = new self();
        $value = $reading->getConfirmedValue() ?? $reading->getRecognizedValue();
        $model->confirmedValue = $value === null ? '' : $decimalArithmetic->normalize($value, $reading->getRegister()->getScale());
        $model->measuredAt = $reading->getMeasuredAt();

        return $model;
    }

    public function measurementTimeFor(MeterReading $reading): \DateTimeImmutable
    {
        $original = $reading->getMeasuredAt();
        // The form displays minutes only. A value correction must preserve the camera timestamp.
        if ($this->measuredAt === null || $this->measuredAt->format('Y-m-d H:i') === $original->format('Y-m-d H:i')) {
            return $original;
        }

        return $this->measuredAt;
    }
}
