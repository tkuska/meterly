<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CalculatedMeter;

final readonly class CalculatedMeterColumn
{
    public function __construct(
        public string $key,
        public CalculatedMeter $calculatedMeter,
    ) {
    }
}
