<?php

declare(strict_types=1);

namespace App\Enum;

enum UtilityType: string
{
    case Water = 'water';
    case Electricity = 'electricity';
    case Heat = 'heat';
    case Gas = 'gas';

    public function label(): string
    {
        return match ($this) {
            self::Water => 'Woda',
            self::Electricity => 'Prąd',
            self::Heat => 'Ciepło',
            self::Gas => 'Gaz',
        };
    }

    public function defaultMeterUnit(): MeterUnit
    {
        return match ($this) {
            self::Water, self::Gas => MeterUnit::CubicMeter,
            self::Electricity => MeterUnit::KilowattHour,
            self::Heat => MeterUnit::Gigajoule,
        };
    }
}
