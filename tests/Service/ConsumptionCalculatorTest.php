<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\CalculatedMeter;
use App\Entity\CalculatedMeterComponent;
use App\Enum\UtilityType;
use App\Enum\MeterUnit;
use App\Enum\MeterRegisterKind;
use App\Entity\ReadingSession;
use App\Service\ConsumptionCalculator;
use App\Service\DecimalArithmetic;
use PHPUnit\Framework\TestCase;

final class ConsumptionCalculatorTest extends TestCase
{
    private ConsumptionCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new ConsumptionCalculator(new DecimalArithmetic());
    }

    public function testCalculatesNormalConsumptionFromTwoLatestConfirmedReadings(): void
    {
        $register = $this->register('Main');
        $session1 = $this->session('Sesja 1', '2026-07-01 09:00:00', '2026-07-01 10:00:00');
        $session2 = $this->session('Sesja 2', '2026-07-11 09:00:00', '2026-07-11 10:00:00');
        $this->reading($register, '100.000000', $session1, '2026-07-01 10:00:00');
        $this->reading($register, '112.500000', $session2, '2026-07-11 10:00:00');

        $result = $this->calculator->calculateRegister($register);

        self::assertSame('normal', $result->status);
        self::assertSame('12.500', $result->consumption);
    }

    public function testLowerCurrentReadingRequiresExplicitHandling(): void
    {
        $register = $this->register('Main');
        $session1 = $this->session('Sesja 1', '2026-07-01 09:00:00', '2026-07-01 10:00:00');
        $session2 = $this->session('Sesja 2', '2026-07-11 09:00:00', '2026-07-11 10:00:00');
        $this->reading($register, '100.000000', $session1, '2026-07-01 10:00:00');
        $this->reading($register, '90.000000', $session2, '2026-07-11 10:00:00');

        $result = $this->calculator->calculateRegister($register);

        self::assertSame('lower_than_previous', $result->status);
        self::assertNull($result->consumption);
    }

    public function testConsumptionForWholeUnitsKeepsAllDigits(): void
    {
        $meter = new Meter('tomek', 'Kuchnia', UtilityType::Electricity);
        $register = new MeterRegister($meter, 'T1', MeterUnit::KilowattHour, 0);
        $meter->addRegister($register);
        $first = $this->session('A', '2026-01-01', '2026-01-01');
        $last = $this->session('B', '2026-02-01', '2026-02-01');
        $this->reading($register, '120.000000', $first, '2026-01-01');
        $this->reading($register, '273.000000', $last, '2026-02-01');

        self::assertSame('153', $this->calculator->calculateRegisterPeriods($register)[0]->consumption);
    }

    public function testBuildsPeriodRowsNewestFirstForPivotTable(): void
    {
        $meter = new Meter('tomek', 'Main meter', UtilityType::Water);
        $register = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter);
        $meter->addRegister($register);
        $session1 = $this->session('Sesja 1', '2026-07-01 09:00:00', '2026-07-01 10:00:00');
        $session2 = $this->session('Sesja 2', '2026-07-11 09:00:00', '2026-07-11 10:00:00');
        $session3 = $this->session('Sesja 3', '2026-07-21 09:00:00', '2026-07-21 10:00:00');
        $this->reading($register, '100.000000', $session1, '2026-07-01 10:00:00');
        $this->reading($register, '112.000000', $session2, '2026-07-11 10:00:00');
        $this->reading($register, '120.500000', $session3, '2026-07-21 10:00:00');

        $report = $this->calculator->buildReport([$meter], []);

        self::assertCount(1, $report->registerColumns);
        self::assertCount(2, $report->periodRows);
        self::assertSame('Sesja 3', $report->periodRows[0]->session->getName());
        self::assertSame('2026-07-11 10:00', $report->periodRows[0]->periodStart->format('Y-m-d H:i'));
        self::assertSame('2026-07-21 10:00', $report->periodRows[0]->periodEnd->format('Y-m-d H:i'));

        $columnKey = $report->registerColumns[0]->key;
        self::assertSame('8.500', $report->periodRows[0]->cells[$columnKey]->consumption);
        self::assertSame('12.000', $report->periodRows[1]->cells[$columnKey]->consumption);
    }

    public function testDecimalArithmeticHandlesLargeScaledValuesWithoutIntegerOverflow(): void
    {
        $decimal = new DecimalArithmetic();

        self::assertSame('999999999999999999.000000', $decimal->subtract('1000000000000000000.000000', '1.000000'));
    }

    public function testCalculatesVirtualMeterDifferenceAndSumFromSessionConsumption(): void
    {
        $meter = new Meter('tomek', 'Main water', UtilityType::Water);
        $subMeterA = new Meter('tomek', 'Submeter A', UtilityType::Water);
        $subMeterB = new Meter('tomek', 'Submeter B', UtilityType::Water);

        $mainRegister = new MeterRegister($meter, 'Główny', MeterUnit::CubicMeter);
        $subRegisterA = new MeterRegister($subMeterA, 'Główny', MeterUnit::CubicMeter);
        $subRegisterB = new MeterRegister($subMeterB, 'Główny', MeterUnit::CubicMeter);
        $meter->addRegister($mainRegister);
        $subMeterA->addRegister($subRegisterA);
        $subMeterB->addRegister($subRegisterB);

        $session1 = $this->session('Sesja 1', '2026-07-01 09:00:00', '2026-07-01 10:00:00', 3);
        $session2 = $this->session('Sesja 2', '2026-07-11 09:00:00', '2026-07-11 10:00:00', 3);

        $this->reading($mainRegister, '100.000000', $session1, '2026-07-01 10:00:00');
        $this->reading($mainRegister, '103.000000', $session2, '2026-07-11 10:00:00');
        $this->reading($subRegisterA, '10.000000', $session1, '2026-07-01 10:00:00');
        $this->reading($subRegisterA, '11.200000', $session2, '2026-07-11 10:00:00');
        $this->reading($subRegisterB, '20.000000', $session1, '2026-07-01 10:00:00');
        $this->reading($subRegisterB, '21.200000', $session2, '2026-07-11 10:00:00');

        $difference = new CalculatedMeter('tomek', 'Difference', MeterUnit::CubicMeter);
        $difference->addComponent(new CalculatedMeterComponent($difference, $mainRegister, null, '1.000000', 0));
        $difference->addComponent(new CalculatedMeterComponent($difference, $subRegisterA, null, '-1.000000', 1));
        $difference->addComponent(new CalculatedMeterComponent($difference, $subRegisterB, null, '-1.000000', 2));

        $sum = new CalculatedMeter('tomek', 'Sum', MeterUnit::CubicMeter);
        $sum->addComponent(new CalculatedMeterComponent($sum, $subRegisterA, null, '1.000000', 0));
        $sum->addComponent(new CalculatedMeterComponent($sum, $subRegisterB, null, '1.000000', 1));

        $report = $this->calculator->buildReport([$meter, $subMeterA, $subMeterB], [$difference, $sum]);

        self::assertCount(2, $report->calculatedMeterColumns);
        self::assertSame('0.600', $report->periodRows[0]->calculatedCells[$report->calculatedMeterColumns[0]->key]->consumption);
        self::assertSame('2.400', $report->periodRows[0]->calculatedCells[$report->calculatedMeterColumns[1]->key]->consumption);
    }

    public function testHiddenRegisterIsNotShownButStillFeedsVisibleCalculatedMeter(): void
    {
        $meter = new Meter('tomek', 'Main water', UtilityType::Water);
        $meterY = new Meter('tomek', 'Y meter', UtilityType::Water);
        $meterZ = new Meter('tomek', 'Z meter', UtilityType::Water);
        $hiddenRegister = new MeterRegister($meter, 'X', MeterUnit::CubicMeter, 3, MeterRegisterKind::General, true);
        $visibleRegisterY = new MeterRegister($meterY, 'Y', MeterUnit::CubicMeter);
        $visibleRegisterZ = new MeterRegister($meterZ, 'Z', MeterUnit::CubicMeter);
        $meter->addRegister($hiddenRegister);
        $meterY->addRegister($visibleRegisterY);
        $meterZ->addRegister($visibleRegisterZ);

        $session1 = $this->session('Sesja 1', '2026-07-01 09:00:00', '2026-07-01 10:00:00', 3);
        $session2 = $this->session('Sesja 2', '2026-07-11 09:00:00', '2026-07-11 10:00:00', 3);

        $this->reading($hiddenRegister, '100.000000', $session1, '2026-07-01 10:00:00');
        $this->reading($hiddenRegister, '110.000000', $session2, '2026-07-11 10:00:00');
        $this->reading($visibleRegisterY, '10.000000', $session1, '2026-07-01 10:00:00');
        $this->reading($visibleRegisterY, '12.000000', $session2, '2026-07-11 10:00:00');
        $this->reading($visibleRegisterZ, '20.000000', $session1, '2026-07-01 10:00:00');
        $this->reading($visibleRegisterZ, '23.000000', $session2, '2026-07-11 10:00:00');

        $visibleCalculated = new CalculatedMeter('tomek', 'X2', MeterUnit::CubicMeter);
        $visibleCalculated->addComponent(new CalculatedMeterComponent($visibleCalculated, $hiddenRegister, null, '1.000000', 0));
        $visibleCalculated->addComponent(new CalculatedMeterComponent($visibleCalculated, $visibleRegisterY, null, '-1.000000', 1));
        $visibleCalculated->addComponent(new CalculatedMeterComponent($visibleCalculated, $visibleRegisterZ, null, '-1.000000', 2));

        $report = $this->calculator->buildReport([$meter, $meterY, $meterZ], [$visibleCalculated]);

        self::assertCount(2, $report->registerColumns);
        self::assertSame('Y meter', $report->registerColumns[0]->register->getMeter()->getName());
        self::assertSame('Z meter', $report->registerColumns[1]->register->getMeter()->getName());
        self::assertCount(1, $report->calculatedMeterColumns);
        self::assertSame('X2', $report->calculatedMeterColumns[0]->calculatedMeter->getName());
        self::assertSame('5.000', $report->periodRows[0]->calculatedCells[$report->calculatedMeterColumns[0]->key]->consumption);
    }

    private function register(string $meterName): MeterRegister
    {
        $meter = new Meter('tomek', $meterName, UtilityType::Water);
        $register = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter);
        $meter->addRegister($register);

        return $register;
    }

    private function session(string $name, string $periodStart, string $periodEnd, int $expectedReadingCount = 1): ReadingSession
    {
        $session = new ReadingSession('tomek', $name, $expectedReadingCount);
        $session->closeComplete(new \DateTimeImmutable($periodStart), new \DateTimeImmutable($periodEnd));

        return $session;
    }

    private function reading(MeterRegister $register, string $value, ReadingSession $session, string $measuredAt): void
    {
        $reading = new MeterReading($register, null, null, new \DateTimeImmutable($measuredAt));
        $reading->confirm($value, 'tomek');
        $reading->assignSession($session);
        $register->getReadings()->add($reading);
    }

}
