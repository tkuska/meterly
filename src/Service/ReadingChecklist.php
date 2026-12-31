<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\ReadingSession;
use App\Enum\MeterReadingStatus;

final readonly class ReadingChecklist
{
    public function __construct(private UtilityTypeGrouping $grouping)
    {
    }

    /**
     * @param list<Meter> $meters
     *
     * @return array<string, list<array{register: MeterRegister, reading: ?MeterReading, lastConfirmed: ?MeterReading, medium: string}>>
     */
    public function build(array $meters, ?ReadingSession $session): array
    {
        $current = [];
        foreach ($session?->getReadings() ?? [] as $reading) {
            $current[$reading->getRegister()->getId()] = $reading;
        }

        $sections = ['review' => [], 'todo' => [], 'confirmed' => [], 'inactive' => []];
        foreach ($this->grouping->groupMeters($meters) as $group) {
            foreach ($group['meters'] as $meter) {
                foreach ($meter->getRegisters() as $register) {
                    $reading = $current[$register->getId()] ?? null;
                    $section = match (true) {
                        !$register->isActive() => 'inactive',
                        null === $reading => 'todo',
                        MeterReadingStatus::Confirmed === $reading->getStatus() => 'confirmed',
                        default => 'review',
                    };
                    $sections[$section][] = [
                        'register' => $register,
                        'reading' => $reading,
                        'lastConfirmed' => $section === 'todo'
                            ? $register->getReadings()->findFirst(static fn (int $key, MeterReading $entry): bool => $entry->getStatus() === MeterReadingStatus::Confirmed)
                            : null,
                        'medium' => $group['label'],
                    ];
                }
            }
        }

        return $sections;
    }
}
