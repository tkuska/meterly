<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CalculatedMeter;

final readonly class CalculatedMeterConsumptionResult
{
    public function __construct(
        public CalculatedMeter $calculatedMeter,
        public string $status,
        public ?string $consumption,
        public ?string $message = null,
    ) {
    }

    public function isNormal(): bool
    {
        return $this->status === 'normal';
    }
}
