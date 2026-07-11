<?php

declare(strict_types=1);

namespace App\Enum;

enum MeterUnit: string
{
    case CubicMeter = 'm3';
    case KilowattHour = 'kWh';
    case Gigajoule = 'Gj';
}
