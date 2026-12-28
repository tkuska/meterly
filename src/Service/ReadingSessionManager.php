<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\ReadingSession;
use App\Enum\ReadingSessionStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ReadingSessionManager
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function ensureOpenSession(string $ownerId): ?ReadingSession
    {
        $existing = $this->syncOpenSession($ownerId);

        if ($existing instanceof ReadingSession) {
            return $existing;
        }

        $expectedReadingCount = $this->expectedReadingCount($ownerId);

        if ($expectedReadingCount === 0) {
            return null;
        }

        $session = new ReadingSession($ownerId, $this->defaultName(), $expectedReadingCount);
        $this->entityManager->persist($session);

        return $session;
    }

    public function syncOpenSession(string $ownerId): ?ReadingSession
    {
        $existing = $this->getOpenSession($ownerId);

        if (!$existing instanceof ReadingSession) {
            return null;
        }

        $existing->setExpectedReadingCount($this->expectedReadingCount($ownerId));

        return $existing;
    }

    public function sessionForNewReading(MeterRegister $register, string $ownerId): ReadingSession
    {
        $session = $this->ensureOpenSession($ownerId);

        if (!$session instanceof ReadingSession) {
            throw new BadRequestHttpException('Brak aktywnej sesji odczytów.');
        }

        if ($this->sessionHasReadingForRegister($session, $register)) {
            throw new DuplicateReadingInSessionException();
        }

        return $session;
    }

    public function attachReadingToSession(MeterReading $reading, string $ownerId): ReadingSession
    {
        $session = $this->sessionForNewReading($reading->getRegister(), $ownerId);
        $reading->assignSession($session);
        $this->entityManager->persist($reading);
        $this->closeIfComplete($session);

        return $session;
    }

    public function closeOpenSession(string $ownerId): ?ReadingSession
    {
        $session = $this->getOpenSession($ownerId);

        if (!$session instanceof ReadingSession) {
            return null;
        }

        if ($this->sessionReadingCount($session) === 0) {
            $this->entityManager->remove($session);

            return null;
        }

        $this->closeAsIncompleteOrComplete($session);

        return $session;
    }

    public function closeOpenSessionIfComplete(string $ownerId): ?ReadingSession
    {
        $session = $this->getOpenSession($ownerId);

        if (!$session instanceof ReadingSession) {
            return null;
        }

        if ($session->getConfirmedReadingCount() < $session->getExpectedReadingCount()) {
            return null;
        }

        $this->closeAsIncompleteOrComplete($session);

        return $session;
    }

    public function reopenSession(ReadingSession $session): ReadingSession
    {
        $openSession = $this->getOpenSession($session->getOwnerId());

        if ($openSession instanceof ReadingSession && $openSession->getId() !== $session->getId()) {
            throw new BadRequestHttpException('Istnieje już otwarta sesja.');
        }

        if ($session->isOpen()) {
            return $session;
        }

        $session->reopen();
        $session->setExpectedReadingCount($this->expectedReadingCount($session->getOwnerId()));

        return $session;
    }

    public function reconcileAfterReadingDeletion(?ReadingSession $session): void
    {
        if (!$session instanceof ReadingSession) {
            return;
        }

        if ($this->sessionReadingCount($session) === 0) {
            $this->entityManager->remove($session);

            return;
        }

        if ($session->getStatus() === ReadingSessionStatus::Open) {
            $this->closeIfComplete($session);

            return;
        }

        if ($session->getConfirmedReadingCount() < $session->getExpectedReadingCount()) {
            $this->applyIncompleteState($session);
        }
    }

    private function closeIfComplete(ReadingSession $session): void
    {
        if ($session->getConfirmedReadingCount() >= $session->getExpectedReadingCount()) {
            $this->applyClosedState($session);
        }
    }

    private function closeAsIncompleteOrComplete(ReadingSession $session): void
    {
        if ($session->getConfirmedReadingCount() >= $session->getExpectedReadingCount()) {
            $this->applyClosedState($session);

            return;
        }

        $this->applyIncompleteState($session);
    }

    private function applyClosedState(ReadingSession $session): void
    {
        [$start, $end] = $this->sessionRange($session);
        $session->closeComplete($start, $end);
    }

    private function applyIncompleteState(ReadingSession $session): void
    {
        [$start, $end] = $this->sessionRange($session);
        $session->closeIncomplete($start, $end);
    }

    public function getOpenSession(string $ownerId): ?ReadingSession
    {
        return $this->entityManager->getRepository(ReadingSession::class)->findOneBy([
            'ownerId' => $ownerId,
            'status' => ReadingSessionStatus::Open,
        ], ['id' => 'DESC']);
    }

    private function expectedReadingCount(string $ownerId): int
    {
        $qb = $this->entityManager->createQueryBuilder();

        return (int) $qb->select('COUNT(register.id)')
            ->from(MeterRegister::class, 'register')
            ->innerJoin('register.meter', 'meter')
            ->where('meter.ownerId = :ownerId')
            ->andWhere('register.isActive = true')
            ->setParameter('ownerId', $ownerId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function sessionReadingCount(ReadingSession $session): int
    {
        if ($session->getId() === null) {
            return 0;
        }

        $qb = $this->entityManager->createQueryBuilder();

        return (int) $qb->select('COUNT(reading.id)')
            ->from(MeterReading::class, 'reading')
            ->where('reading.session = :session')
            ->setParameter('session', $session)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable}
     */
    private function sessionRange(ReadingSession $session): array
    {
        $readings = $session->getReadings()->toArray();

        if ($readings === []) {
            return [null, null];
        }

        usort($readings, static function (MeterReading $left, MeterReading $right): int {
            $dateCompare = $left->getMeasuredAt() <=> $right->getMeasuredAt();

            if ($dateCompare !== 0) {
                return $dateCompare;
            }

            return ($left->getId() ?? 0) <=> ($right->getId() ?? 0);
        });

        $first = $readings[0]->getMeasuredAt();
        $last = $readings[array_key_last($readings)]->getMeasuredAt();

        return [$first, $last];
    }

    private function sessionHasReadingForRegister(ReadingSession $session, MeterRegister $register): bool
    {
        if ($session->getId() === null) {
            foreach ($session->getReadings() as $reading) {
                if ($reading->getRegister() === $register) {
                    return true;
                }
            }

            return false;
        }

        $qb = $this->entityManager->createQueryBuilder();

        return (bool) $qb->select('COUNT(reading.id)')
            ->from(MeterReading::class, 'reading')
            ->where('reading.session = :session')
            ->andWhere('reading.register = :register')
            ->setParameter('session', $session)
            ->setParameter('register', $register)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function defaultName(): string
    {
        return 'Sesja '.(new \DateTimeImmutable())->format('Y-m-d H:i');
    }
}
