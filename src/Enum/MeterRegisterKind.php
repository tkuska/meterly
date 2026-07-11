<?php

declare(strict_types=1);

namespace App\Enum;

enum MeterRegisterKind: string
{
    case General = 'general';
    case Tariff = 'tariff';
    case Import = 'import';
    case Export = 'export';
}
