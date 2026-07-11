<?php

declare(strict_types=1);

namespace App\Service;

final readonly class ConsumptionReport
{
    /**
     * @param list<RegisterConsumptionResult> $registerResults Latest result per register.
     * @param list<ConsumptionRegisterColumn> $registerColumns
     * @param list<PeriodConsumptionRow>      $periodRows
     * @param list<CalculatedMeterColumn>     $calculatedMeterColumns
     * @param list<CalculatedMeterConsumptionResult> $calculatedMeterResults
     */
    public function __construct(
        public array $registerResults,
        public array $registerColumns,
        public array $periodRows,
        public array $calculatedMeterColumns = [],
        public array $calculatedMeterResults = [],
    ) {
    }
}
