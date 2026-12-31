<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\RecognitionAttempt;
use App\Entity\RecognitionCandidate;
use App\Enum\MeterReadingStatus;
use App\Enum\RecognitionAttemptStatus;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MeterReadingRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function photoSuggestion(MeterReading $reading): ?RecognitionCandidate
    {
        $photo = $reading->getPhoto();
        if ($photo === null || $photo->getOwnerId() !== $reading->getRegister()->getMeter()->getOwnerId()) {
            return null;
        }

        $attempt = $this->em->getRepository(RecognitionAttempt::class)->findOneBy(['photo' => $photo], ['id' => 'DESC']);
        if ($attempt?->getStatus() !== RecognitionAttemptStatus::Succeeded) {
            return null;
        }

        return $attempt->getCandidates()->first() ?: null;
    }

    public function previousConfirmedValue(MeterRegister $register, \DateTimeImmutable $measuredAt, ?int $readingId): ?string
    {
        $query = $this->em->getRepository(MeterReading::class)->createQueryBuilder('r')
            ->select('r.confirmedValue')
            ->where('r.register = :register')
            ->andWhere('r.status = :confirmed')
            ->setParameter('register', $register)
            ->setParameter('confirmed', MeterReadingStatus::Confirmed)
            ->setParameter('measuredAt', $measuredAt)
            ->orderBy('r.measuredAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults(1);

        if ($readingId === null) {
            $query->andWhere('r.measuredAt < :measuredAt');
        } else {
            $query->andWhere('r.id != :readingId')
                ->andWhere('r.measuredAt < :measuredAt OR (r.measuredAt = :measuredAt AND r.id < :readingId)')
                ->setParameter('readingId', $readingId);
        }

        return $query->getQuery()->getOneOrNullResult()['confirmedValue'] ?? null;
    }
}
