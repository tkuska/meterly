<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MeterReading;
use App\Entity\MeterRegister;

final readonly class RegisterConsumptionResult
{
    public function __construct(
        public MeterRegister $register,
        public string $status,
        public ?string $consumption,
        public ?MeterReading $previousReading,
        public ?MeterReading $currentReading,
        public ?string $message = null,
    ) {
    }

    public function isNormal(): bool
    {
        return $this->status === 'normal';
    }
}
