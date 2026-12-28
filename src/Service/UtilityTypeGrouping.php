<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CalculatedMeter;
use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\ReadingSession;
use App\Enum\UtilityType;

final readonly class UtilityTypeGrouping
{
    /**
     * @param list<Meter>         $meters
     *
     * @return list<array{utilityType: UtilityType, label: string, meters: list<Meter>}>
     */
    public function groupMeters(array $meters): array
    {
        $meterGroups = [];

        foreach ($meters as $meter) {
            if (!$meter instanceof Meter) {
                continue;
            }

            $meterGroups[$meter->getUtilityType()->value][] = $meter;
        }

        $groups = [];
        foreach (UtilityType::cases() as $utilityType) {
            $groupMeters = $meterGroups[$utilityType->value] ?? [];

            if ($groupMeters === []) {
                continue;
            }

            usort($groupMeters, fn (Meter $left, Meter $right): int => $this->compareMeters($left, $right));

            $groups[] = [
                'utilityType' => $utilityType,
                'label' => $this->label($utilityType),
                'meters' => $groupMeters,
            ];
        }

        return $groups;
    }

    /**
     * Follow source registers rather than units: both gas and water can use m³.
     *
     * @param list<Meter> $meters Physical meters of one utility and owner.
     * @param list<CalculatedMeter> $calculatedMeters
     * @return list<CalculatedMeter>
     */
    public function calculatedMetersFor(array $meters, array $calculatedMeters): array
    {
        $registers = [];
        foreach ($meters as $meter) {
            foreach ($meter->getRegisters() as $register) {
                $registers[spl_object_id($register)] = true;
            }
        }

        $matches = [];
        $result = [];
        foreach ($calculatedMeters as $meter) {
            if ($this->usesOnlyRegisters($meter, $registers, $matches)) {
                $result[] = $meter;
            }
        }

        return $result;
    }

    /**
     * @param array<int, true> $registers
     * @param array<int, bool> $matches
     */
    private function usesOnlyRegisters(CalculatedMeter $meter, array $registers, array &$matches): bool
    {
        $id = spl_object_id($meter);
        if (isset($matches[$id])) {
            return $matches[$id];
        }

        // A dependency pointing back to an unfinished calculation is a cycle.
        $matches[$id] = false;
        foreach ($meter->getComponents() as $component) {
            $register = $component->getSourceRegister();
            if ($register !== null) {
                if (!isset($registers[spl_object_id($register)])) {
                    return false;
                }
                continue;
            }
            $source = $component->getSourceCalculatedMeter();
            if ($source === null || $source->getOwnerId() !== $meter->getOwnerId()
                || !$this->usesOnlyRegisters($source, $registers, $matches)) {
                return false;
            }
        }

        return $matches[$id] = !$meter->getComponents()->isEmpty();
    }

    /**
     * @param list<ReadingSession> $sessions
     *
     * @return list<array{utilityType: UtilityType, label: string, sessions: list<ReadingSession>}>
     */
    public function groupSessions(array $sessions): array
    {
        $groups = [];

        foreach ($sessions as $session) {
            if (!$session instanceof ReadingSession) {
                continue;
            }

            $sessionUtilityTypes = [];

            foreach ($session->getReadings() as $reading) {
                if (!$reading instanceof MeterReading) {
                    continue;
                }

                $utilityType = $reading->getRegister()->getMeter()->getUtilityType();
                $sessionUtilityTypes[$utilityType->value] = $utilityType;
            }

            foreach ($sessionUtilityTypes as $utilityType) {
                $groups[$utilityType->value]['utilityType'] = $utilityType;
                $groups[$utilityType->value]['label'] = $this->label($utilityType);
                $groups[$utilityType->value]['sessions'][] = $session;
            }
        }

        foreach ($groups as &$group) {
            usort($group['sessions'], fn (ReadingSession $left, ReadingSession $right): int => $this->sessionSortValue($right) <=> $this->sessionSortValue($left));
        }
        unset($group);

        $ordered = [];
        foreach (UtilityType::cases() as $utilityType) {
            if (!isset($groups[$utilityType->value])) {
                continue;
            }

            $ordered[] = $groups[$utilityType->value];
        }

        return $ordered;
    }

    /**
     * @param list<Meter> $meters
     *
     * @return list<array{utilityType: UtilityType, label: string, meters: list<Meter>}>
     */
    public function groupMetersForSelection(array $meters): array
    {
        return $this->groupMeters($meters);
    }

    public function label(UtilityType $utilityType): string
    {
        return match ($utilityType) {
            UtilityType::Water => 'Woda',
            UtilityType::Electricity => 'Prąd',
            UtilityType::Heat => 'Ciepło',
            UtilityType::Gas => 'Gaz',
        };
    }

    private function sessionSortValue(ReadingSession $session): \DateTimeImmutable
    {
        return $session->getPeriodEnd() ?? $session->getClosedAt() ?? $session->getCreatedAt();
    }

    private function compareMeters(Meter $left, Meter $right): int
    {
        $nameCompare = strcmp(mb_strtolower($left->getName()), mb_strtolower($right->getName()));

        if ($nameCompare !== 0) {
            return $nameCompare;
        }

        return ($left->getId() ?? 0) <=> ($right->getId() ?? 0);
    }
}
