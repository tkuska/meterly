<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Meter;
use App\Entity\MeterRegister;
use App\Enum\MeterReadingStatus;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MeterOverviewRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<Meter> */
    public function metersWithRegisters(string $owner): array
    {
        return $this->em->getRepository(Meter::class)->createQueryBuilder('m')
            ->addSelect('reg')
            ->leftJoin('m.registers', 'reg')
            ->where('m.ownerId = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()->getResult();
    }

    /** @return array<int, array{confirmed_value: string, measured_at: string}> */
    public function latestConfirmedByRegister(string $owner): array
    {
        return $this->em->getConnection()->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT DISTINCT ON (v.register_id) v.register_id, v.confirmed_value, v.measured_at
            FROM meter_reading v
            JOIN meter_register r ON r.id = v.register_id
            JOIN meter m ON m.id = r.meter_id
            WHERE m.owner_id = :owner AND v.status = :confirmed AND v.confirmed_value IS NOT NULL
            ORDER BY v.register_id, v.measured_at DESC, v.id DESC
            SQL, ['owner' => $owner, 'confirmed' => MeterReadingStatus::Confirmed->value]);
    }

    /** @return list<MeterRegister> */
    public function registersWithHistory(Meter $meter): array
    {
        return $this->em->getRepository(MeterRegister::class)->createQueryBuilder('reg')
            ->addSelect('reading', 'session')
            ->leftJoin('reg.readings', 'reading')
            ->leftJoin('reading.session', 'session')
            ->where('reg.meter = :meter')
            ->setParameter('meter', $meter)
            ->orderBy('reg.id')
            ->getQuery()->getResult();
    }
}
