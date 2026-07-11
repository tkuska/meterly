<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CalculatedMeter;
use App\Entity\CalculatedMeterComponent;
use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\ReadingSession;
use App\Enum\MeterReadingStatus;
use App\Enum\ReadingSessionStatus;

final class ConsumptionCalculator
{
    public function __construct(private readonly DecimalArithmetic $decimal)
    {
    }

    /**
     * @param list<Meter>           $meters
     * @param list<CalculatedMeter> $calculatedMeters
     */
    public function buildReport(array $meters, array $calculatedMeters = []): ConsumptionReport
    {
        $registerResults = [];
        $registerColumns = [];
        $periodRows = [];

        foreach ($meters as $meter) {
            foreach ($meter->getRegisters() as $register) {
                $registerKey = $this->registerKey($register);
                $registerReadings = $this->confirmedReadings($register);
                $registerResults[$registerKey] = $this->calculateRegisterFromReadings($register, $registerReadings);
                if (!$register->isHiddenInConsumption()) {
                    $registerColumns[] = new ConsumptionRegisterColumn($registerKey, $register);
                }

                for ($i = 0, $count = count($registerReadings) - 1; $i < $count; ++$i) {
                    $currentReading = $registerReadings[$i];
                    $previousReading = $registerReadings[$i + 1];
                    $currentSession = $currentReading->getSession();

                    if (!$currentSession instanceof ReadingSession) {
                        continue;
                    }

                    $periodKey = $this->sessionKey($currentSession);

                    if (!isset($periodRows[$periodKey])) {
                        $periodRows[$periodKey] = [
                            'session' => $currentSession,
                            'periodStart' => null,
                            'periodEnd' => null,
                            'cells' => [],
                        ];
                    }

                    $periodRows[$periodKey]['cells'][$registerKey] = $this->calculatePair($register, $previousReading, $currentReading);
                    $periodRows[$periodKey]['periodStart'] = $this->minDate(
                        $periodRows[$periodKey]['periodStart'],
                        $previousReading->getMeasuredAt(),
                    );
                    $periodRows[$periodKey]['periodEnd'] = $this->maxDate(
                        $periodRows[$periodKey]['periodEnd'],
                        $currentReading->getMeasuredAt(),
                    );
                }
            }
        }

        uasort($periodRows, fn (array $left, array $right): int => $this->sessionSortValue($right['session']) <=> $this->sessionSortValue($left['session']));

        $calculatedColumns = [];
        $calculatedResults = [];
        $calculatedCache = [];
        $calculatedMeterMap = [];

        foreach ($calculatedMeters as $calculatedMeter) {
            if (!$calculatedMeter instanceof CalculatedMeter || !$calculatedMeter->isActive()) {
                continue;
            }

            $key = $this->calculatedMeterKey($calculatedMeter);
            $calculatedMeterMap[$key] = $calculatedMeter;

            if (!$calculatedMeter->isHiddenInConsumption()) {
                $calculatedColumns[] = new CalculatedMeterColumn($key, $calculatedMeter);
            }
        }

        foreach ($periodRows as $periodKey => &$row) {
            foreach ($calculatedColumns as $column) {
                $stack = [];
                $result = $this->evaluateCalculatedMeter(
                    $column->calculatedMeter,
                    $periodKey,
                    $periodRows,
                    $calculatedMeterMap,
                    $calculatedCache,
                    $stack,
                );
                $row['calculatedCells'][$column->key] = $result;

                if (!isset($calculatedResults[$column->key])) {
                    $calculatedResults[$column->key] = $result;
                }
            }
        }
        unset($row);

        $periodRowObjects = array_map(
            static fn (array $row): PeriodConsumptionRow => new PeriodConsumptionRow(
                $row['session'],
                $row['periodStart'],
                $row['periodEnd'],
                $row['cells'],
                $row['calculatedCells'] ?? [],
            ),
            array_values($periodRows),
        );

        return new ConsumptionReport(array_values($registerResults), $registerColumns, $periodRowObjects, $calculatedColumns, array_values($calculatedResults));
    }

    public function calculateRegister(MeterRegister $register): RegisterConsumptionResult
    {
        return $this->calculateRegisterFromReadings($register, $this->confirmedReadings($register));
    }

    /**
     * @param list<MeterReading> $readings
     */
    private function calculateRegisterFromReadings(MeterRegister $register, array $readings): RegisterConsumptionResult
    {

        if (count($readings) < 2) {
            return new RegisterConsumptionResult($register, 'incomplete', null, $readings[1] ?? null, $readings[0] ?? null, 'Za mało potwierdzonych odczytów.');
        }

        return $this->calculatePair($register, $readings[1], $readings[0]);
    }

    /**
     * @return list<RegisterConsumptionResult>
     */
    public function calculateRegisterPeriods(MeterRegister $register): array
    {
        $readings = $this->confirmedReadings($register);
        $results = [];

        for ($i = 0, $count = count($readings) - 1; $i < $count; ++$i) {
            $results[] = $this->calculatePair($register, $readings[$i + 1], $readings[$i]);
        }

        return $results;
    }

    private function calculatePair(MeterRegister $register, MeterReading $previous, MeterReading $current): RegisterConsumptionResult
    {
        $scale = $register->getScale();
        $currentValue = $current->getConfirmedValue();
        $previousValue = $previous->getConfirmedValue();

        if ($currentValue === null || $previousValue === null) {
            return new RegisterConsumptionResult($register, 'incomplete', null, $previous, $current, 'Brak wartości potwierdzonej.');
        }

        if ($this->decimal->compare($currentValue, $previousValue, $scale) < 0) {
            return new RegisterConsumptionResult($register, 'lower_than_previous', null, $previous, $current, 'Odczyt jest niższy niż poprzedni i wymaga klasyfikacji resetu, wymiany albo rollover.');
        }

        return new RegisterConsumptionResult(
            $register,
            'normal',
            $this->decimal->subtract($currentValue, $previousValue, $scale),
            $previous,
            $current,
        );
    }

    private function registerKey(MeterRegister $register): string
    {
        return $this->registerKeyFromObjectId(spl_object_id($register));
    }

    private function registerKeyFromObjectId(int $objectId): string
    {
        return 'r'.$objectId;
    }

    private function calculatedMeterKey(CalculatedMeter $calculatedMeter): string
    {
        return 'c'.spl_object_id($calculatedMeter);
    }

    private function sessionKey(ReadingSession $session): string
    {
        return $session->getId() !== null ? 's'.$session->getId() : 'o'.spl_object_id($session);
    }

    private function sessionSortValue(ReadingSession $session): \DateTimeImmutable
    {
        return $session->getPeriodEnd() ?? $session->getClosedAt() ?? $session->getCreatedAt();
    }

    private function minDate(?\DateTimeImmutable $left, \DateTimeImmutable $right): \DateTimeImmutable
    {
        if (!$left instanceof \DateTimeImmutable) {
            return $right;
        }

        return $left <= $right ? $left : $right;
    }

    private function maxDate(?\DateTimeImmutable $left, \DateTimeImmutable $right): \DateTimeImmutable
    {
        if (!$left instanceof \DateTimeImmutable) {
            return $right;
        }

        return $left >= $right ? $left : $right;
    }

    /**
     * @return list<MeterReading>
     */
    private function confirmedReadings(MeterRegister $register): array
    {
        $readings = array_filter(
            $register->getReadings()->toArray(),
            static fn (MeterReading $reading): bool => $reading->getStatus() === MeterReadingStatus::Confirmed
                && $reading->getSession() instanceof ReadingSession
                && $reading->getSession()->getStatus() === ReadingSessionStatus::Closed,
        );

        usort($readings, static function (MeterReading $left, MeterReading $right): int {
            $leftSession = $left->getSession();
            $rightSession = $right->getSession();
            $leftSort = $leftSession?->getPeriodEnd() ?? $leftSession?->getClosedAt() ?? $leftSession?->getCreatedAt() ?? $left->getMeasuredAt();
            $rightSort = $rightSession?->getPeriodEnd() ?? $rightSession?->getClosedAt() ?? $rightSession?->getCreatedAt() ?? $right->getMeasuredAt();
            $dateCompare = $rightSort <=> $leftSort;

            if ($dateCompare !== 0) {
                return $dateCompare;
            }

            return ($right->getId() ?? 0) <=> ($left->getId() ?? 0);
        });

        return array_values($readings);
    }

    /**
     * @param array<string, array{session: ReadingSession, cells: array<string, RegisterConsumptionResult>, calculatedCells?: array<string, CalculatedMeterConsumptionResult>}> $periodRows
     * @param array<string, CalculatedMeter> $calculatedMeterMap
     * @param array<string, array<string, CalculatedMeterConsumptionResult>> $cache
     * @param list<string> $stack
     */
    private function evaluateCalculatedMeter(
        CalculatedMeter $calculatedMeter,
        string $sessionKey,
        array $periodRows,
        array $calculatedMeterMap,
        array &$cache,
        array &$stack,
    ): CalculatedMeterConsumptionResult {
        $meterKey = $this->calculatedMeterKey($calculatedMeter);
        $scale = $calculatedMeter->getScale();

        if (isset($cache[$sessionKey][$meterKey])) {
            return $cache[$sessionKey][$meterKey];
        }

        if (in_array($meterKey, $stack, true)) {
            return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
                $calculatedMeter,
                'cycle',
                null,
                'Wykryto cykl zależności w liczniku wirtualnym.',
            );
        }

        $stack[] = $meterKey;
        $components = $calculatedMeter->getComponents()->toArray();

        if ($components === []) {
            array_pop($stack);

            return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
                $calculatedMeter,
                'incomplete',
                null,
                'Licznik wirtualny nie ma zdefiniowanych komponentów.',
            );
        }

        $values = [];

        foreach ($components as $component) {
            if (!$component instanceof CalculatedMeterComponent) {
                continue;
            }

            $sourceValue = null;
            $sourceUnit = null;

            if ($component->hasSourceRegister()) {
                $sourceRegister = $component->getSourceRegister();

                if (!$sourceRegister instanceof MeterRegister) {
                    array_pop($stack);

                    return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
                        $calculatedMeter,
                        'incomplete',
                        null,
                        'Brak źródła komponentu.',
                    );
                }

                if ($sourceRegister->getUnit() !== $calculatedMeter->getUnit()) {
                    array_pop($stack);

                    return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
                        $calculatedMeter,
                        'unit_mismatch',
                        null,
                        'Jednostka komponentu nie zgadza się z jednostką licznika wirtualnego.',
                    );
                }

                $sourceKey = $this->registerKey($sourceRegister);
                $sourceCell = $periodRows[$sessionKey]['cells'][$sourceKey] ?? null;

                if (!$sourceCell instanceof RegisterConsumptionResult) {
                    array_pop($stack);

                    return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
                        $calculatedMeter,
                        'incomplete',
                        null,
                        'Brak zużycia z licznika źródłowego w tej sesji.',
                    );
                }

                if (!$sourceCell->isNormal() || $sourceCell->consumption === null) {
                    array_pop($stack);

                    return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
                        $calculatedMeter,
                        'incomplete',
                        null,
                        'Źródło ma niekompletne zużycie.',
                    );
                }

                $sourceValue = $sourceCell->consumption;
                $sourceUnit = $sourceRegister->getUnit();
            } elseif ($component->hasSourceCalculatedMeter()) {
                $sourceCalculatedMeter = $component->getSourceCalculatedMeter();

                if (!$sourceCalculatedMeter instanceof CalculatedMeter) {
                    array_pop($stack);

                    return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
                        $calculatedMeter,
                        'incomplete',
                        null,
                        'Brak źródła komponentu.',
                    );
                }

                if ($sourceCalculatedMeter === $calculatedMeter) {
                    array_pop($stack);

                    return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
                        $calculatedMeter,
                        'cycle',
                        null,
                        'Licznik wirtualny nie może zależeć od samego siebie.',
                    );
                }

                if ($sourceCalculatedMeter->getUnit() !== $calculatedMeter->getUnit()) {
                    array_pop($stack);

                    return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
                        $calculatedMeter,
                        'unit_mismatch',
                        null,
                        'Jednostka komponentu nie zgadza się z jednostką licznika wirtualnego.',
                    );
                }

                $sourceResult = $this->evaluateCalculatedMeter(
                    $sourceCalculatedMeter,
                    $sessionKey,
                    $periodRows,
                    $calculatedMeterMap,
                    $cache,
                    $stack,
                );

                if (!$sourceResult->isNormal() || $sourceResult->consumption === null) {
                    array_pop($stack);

                    return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
                        $calculatedMeter,
                        $sourceResult->status,
                        null,
                        $sourceResult->message ?? 'Źródło ma niekompletne zużycie.',
                    );
                }

                $sourceValue = $sourceResult->consumption;
                $sourceUnit = $sourceCalculatedMeter->getUnit();
            }

            if ($sourceValue === null || $sourceUnit === null) {
                array_pop($stack);

                return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
                    $calculatedMeter,
                    'incomplete',
                    null,
                    'Nie udało się odczytać źródła komponentu.',
                );
            }

            $coefficient = $component->getCoefficient();
            $values[] = $this->decimal->multiply($sourceValue, $coefficient, $scale);
        }

        array_pop($stack);

        return $cache[$sessionKey][$meterKey] = new CalculatedMeterConsumptionResult(
            $calculatedMeter,
            'normal',
            $this->decimal->sum($values, $scale),
        );
    }
}
