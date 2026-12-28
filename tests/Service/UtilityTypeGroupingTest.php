<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\CalculatedMeter;
use App\Entity\CalculatedMeterComponent;
use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\ReadingSession;
use App\Enum\MeterUnit;
use App\Enum\UtilityType;
use App\Service\UtilityTypeGrouping;
use PHPUnit\Framework\TestCase;

final class UtilityTypeGroupingTest extends TestCase
{
    public function testMixedSourcesAndCyclesDoNotBelongToASingleUtility(): void
    {
        $water = new Meter('tomek', 'Water', UtilityType::Water);
        $gas = new Meter('tomek', 'Gas', UtilityType::Gas);
        $water->addRegister($a = new MeterRegister($water, 'Main', MeterUnit::CubicMeter));
        $gas->addRegister($b = new MeterRegister($gas, 'Main', MeterUnit::CubicMeter));

        $mixed = new CalculatedMeter('tomek', 'Mixed', MeterUnit::CubicMeter);
        $mixed->addComponent(new CalculatedMeterComponent($mixed, $a, null, '1', 0));
        $mixed->addComponent(new CalculatedMeterComponent($mixed, $b, null, '1', 1));
        $cycle = new CalculatedMeter('tomek', 'Cycle', MeterUnit::CubicMeter);
        $cycle->addComponent(new CalculatedMeterComponent($cycle, $a, null, '1', 0));
        $cycle->addComponent(new CalculatedMeterComponent($cycle, null, $cycle, '1', 1));

        $grouping = new UtilityTypeGrouping();
        self::assertSame([], $grouping->calculatedMetersFor([$water], [$mixed, $cycle]));
        self::assertSame([], $grouping->calculatedMetersFor([$gas], [$mixed, $cycle]));
    }

    public function testGroupsMetersAndSessionsByUtilityType(): void
    {
        $grouping = new UtilityTypeGrouping();

        $waterMeter = new Meter('tomek', 'Water meter', UtilityType::Water);
        $electricityMeter = new Meter('tomek', 'Power meter', UtilityType::Electricity);
        $heatMeter = new Meter('tomek', 'Heat meter', UtilityType::Heat);

        $waterRegister = new MeterRegister($waterMeter, 'Main', MeterUnit::CubicMeter);
        $electricityRegister = new MeterRegister($electricityMeter, 'Main', MeterUnit::KilowattHour);
        $heatRegister = new MeterRegister($heatMeter, 'Main', MeterUnit::Gigajoule);
        $waterMeter->addRegister($waterRegister);
        $electricityMeter->addRegister($electricityRegister);
        $heatMeter->addRegister($heatRegister);

        $meterGroups = $grouping->groupMeters([$electricityMeter, $heatMeter, $waterMeter]);
        self::assertSame(['Woda', 'Prąd', 'Ciepło'], array_column($meterGroups, 'label'));

        $session = new ReadingSession('tomek', 'Sesja 1', 3);
        $readingWater = new MeterReading($waterRegister, null, null, new \DateTimeImmutable('2026-07-11 10:00:00'));
        $readingElectricity = new MeterReading($electricityRegister, null, null, new \DateTimeImmutable('2026-07-11 10:00:00'));
        $readingHeat = new MeterReading($heatRegister, null, null, new \DateTimeImmutable('2026-07-11 10:00:00'));
        $readingWater->confirm('10.000000', 'tomek');
        $readingElectricity->confirm('10.000000', 'tomek');
        $readingHeat->confirm('10.000000', 'tomek');
        $session->addReading($readingWater);
        $session->addReading($readingElectricity);
        $session->addReading($readingHeat);

        $sessionGroups = $grouping->groupSessions([$session]);
        self::assertSame(['Woda', 'Prąd', 'Ciepło'], array_column($sessionGroups, 'label'));
        self::assertCount(1, $sessionGroups[0]['sessions']);
        self::assertSame('Sesja 1', $sessionGroups[0]['sessions'][0]->getName());
    }
}
