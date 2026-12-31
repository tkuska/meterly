<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MeterReading;
use App\Repository\MeterReadingRepository;

final readonly class ReadingConfirmation
{
    public function __construct(
        private MeterReadingRepository $readings,
        private DecimalArithmetic $decimal,
    ) {
    }

    public function confirm(MeterReading $reading, string $value, string $ownerId, ?\DateTimeImmutable $measuredAt = null): void
    {
        $register = $reading->getRegister();
        $scale = $register->getScale();
        $measuredAt ??= $reading->getMeasuredAt();
        $value = $this->decimal->normalize($value, $scale);
        $previous = $this->readings->previousConfirmedValue($register, $measuredAt, $reading->getId());

        if ($previous !== null && $this->decimal->compare($value, $previous, $scale) < 0) {
            throw new \DomainException(sprintf(
                'Stan licznika nie może być mniejszy niż poprzedni odczyt. Wcześniej zapisano %s %s.',
                $this->decimal->normalize($previous, $scale),
                $register->getUnit()->value,
            ));
        }

        // Compare the first confirmation with the OCR of the frame under review.
        if ($reading->canReplacePhoto()) {
            $suggestion = $this->readings->photoSuggestion($reading);
            if ($suggestion !== null) {
                $reading->setRecognitionCandidate($suggestion);
            }
        }
        $reading->updateConfirmedReading($this->decimal->normalize($value, 6), $measuredAt, $ownerId);
    }
}
