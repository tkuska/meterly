<?php

declare(strict_types=1);

namespace App\Enum;

enum UtilityType: string
{
    case Water = 'water';
    case Electricity = 'electricity';
    case Heat = 'heat';
    case Gas = 'gas';
}
