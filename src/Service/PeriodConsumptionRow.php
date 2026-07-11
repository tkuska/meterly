<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ReadingSession;

final readonly class PeriodConsumptionRow
{
    /**
     * @param array<string, RegisterConsumptionResult> $cells
     */
    public function __construct(
        public ReadingSession $session,
        public ?\DateTimeImmutable $periodStart,
        public ?\DateTimeImmutable $periodEnd,
        public array $cells,
        public array $calculatedCells = [],
    ) {
    }
}
