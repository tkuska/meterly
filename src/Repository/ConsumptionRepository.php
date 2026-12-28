<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CalculatedMeter;
use App\Entity\Meter;
use App\Enum\UtilityType;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ConsumptionRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<UtilityType> */
    public function utilityTypes(string $owner): array
    {
        $available = $this->em->getRepository(Meter::class)->createQueryBuilder('m')
            ->select('DISTINCT m.utilityType')
            ->where('m.ownerId = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()->getSingleColumnResult();

        return array_values(array_filter(
            UtilityType::cases(),
            static fn (UtilityType $type): bool => in_array($type->value, $available, true),
        ));
    }

    /** @return list<Meter> */
    public function meters(string $owner, UtilityType $type): array
    {
        return $this->em->getRepository(Meter::class)->createQueryBuilder('m')
            ->addSelect('reg', 'reading', 'session')
            ->leftJoin('m.registers', 'reg')
            ->leftJoin('reg.readings', 'reading')
            ->leftJoin('reading.session', 'session')
            ->where('m.ownerId = :owner AND m.utilityType = :type')
            ->setParameter('owner', $owner)
            ->setParameter('type', $type)
            ->orderBy('m.name')->addOrderBy('m.id')
            ->getQuery()->getResult();
    }

    /** @return list<CalculatedMeter> */
    public function calculatedMeters(string $owner): array
    {
        return $this->em->getRepository(CalculatedMeter::class)->createQueryBuilder('m')
            ->addSelect('component')
            ->leftJoin('m.components', 'component')
            ->where('m.ownerId = :owner AND m.isActive = true')
            ->setParameter('owner', $owner)
            ->orderBy('m.name')->addOrderBy('m.id')
            ->getQuery()->getResult();
    }
}
