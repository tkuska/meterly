<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MeterRegister;

final readonly class ConsumptionRegisterColumn
{
    public function __construct(
        public string $key,
        public MeterRegister $register,
    ) {
    }
}
