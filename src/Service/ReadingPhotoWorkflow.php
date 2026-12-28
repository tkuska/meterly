<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MeterPhoto;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\RecognitionAttempt;
use App\Entity\RecognitionCandidate;
use App\Service\Recognition\RecognitionCrop;
use App\Service\Recognition\MeterReadingRecognizerInterface;
use App\Service\Recognition\RecognitionServiceException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class ReadingPhotoWorkflow
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MeterPhotoStorage $photoStorage,
        private MeterReadingRecognizerInterface $recognizer,
        private ReadingSessionManager $readingSessionManager,
    ) {
    }

    /**
     * @return array{reading: MeterReading, warnings: list<string>}
     */
    public function createReadingFromPhoto(MeterRegister $register, UploadedFile $photo, \DateTimeImmutable $measuredAt, string $ownerId, ?RecognitionCrop $recognitionCrop = null): array
    {
        $this->entityManager->beginTransaction();

        try {
            $session = $this->readingSessionManager->sessionForNewReading($register, $ownerId);

            $storedPhoto = $this->photoStorage->store(
                $photo,
                $ownerId,
                $register,
                $session,
                $recognitionCrop,
            );
            [$topCandidate, $warnings] = $this->recognize($storedPhoto);
            $reading = new MeterReading($register, null, $storedPhoto, $measuredAt);
            if ($topCandidate !== null) {
                $reading->setRecognitionCandidate($topCandidate);
            }

            $reading->assignSession($session);
            $this->entityManager->persist($reading);

            $this->entityManager->flush();
            $this->entityManager->commit();

            return [
                'reading' => $reading,
                'warnings' => $warnings,
            ];
        } catch (\Throwable $throwable) {
            $this->entityManager->rollback();
            throw $throwable;
        }
    }

    /** @return list<string> */
    public function replacePhoto(MeterReading $reading, UploadedFile $file, string $ownerId, RecognitionCrop $crop): array
    {
        $session = $reading->getSession();
        $previous = $reading->getPhoto();
        if (!$reading->canReplacePhoto() || $previous?->getOwnerId() !== $ownerId
            || $session?->getOwnerId() !== $ownerId || $reading->getRegister()->getMeter()->getOwnerId() !== $ownerId
        ) {
            throw new \DomainException('Nie można zmienić zdjęcia tego odczytu.');
        }

        $photo = $this->photoStorage->store($file, $ownerId, $reading->getRegister(), $session, $crop);
        try {
            [$candidate, $warnings] = $this->recognize($photo);
            // Do not hold database locks while the recognition service processes the image.
            $this->entityManager->wrapInTransaction(function () use ($reading, $previous, $session, $photo, $candidate): void {
                $this->entityManager->refresh($session, LockMode::PESSIMISTIC_READ);
                $this->entityManager->refresh($reading, LockMode::PESSIMISTIC_WRITE);
                if ($reading->getPhoto() !== $previous) {
                    throw new \DomainException('Zdjęcie zostało już zmienione. Sprawdź aktualny odczyt.');
                }
                $reading->replacePhoto($photo, $candidate);
            });

            return $warnings;
        } catch (\Throwable $exception) {
            $this->photoStorage->discardUpload($photo);
            throw $exception;
        }
    }

    /** @return array{?RecognitionCandidate, list<string>} */
    private function recognize(MeterPhoto $storedPhoto): array
    {
        $attempt = new RecognitionAttempt($storedPhoto);
        $attempt->markProcessing();

        $warnings = [];
        $topCandidate = null;

        try {
            $absolutePath = $this->photoStorage->absolutePath($storedPhoto);
            $result = $this->recognizer->recognize(
                $absolutePath,
                $storedPhoto->getMimeType(),
            );
            $attempt->markSucceeded($result->provider, $result->modelName, $result->modelVersion, $result->rawResult);
            $warnings = $result->warnings;

            foreach ($result->candidates as $rank => $candidateData) {
                $candidate = new RecognitionCandidate(
                    $attempt,
                    $candidateData->rawValue,
                    $candidateData->normalizedValue,
                    $candidateData->confidence,
                    $rank + 1,
                );
                $attempt->addCandidate($candidate);
                $topCandidate ??= $candidate;
            }
        } catch (RecognitionServiceException $exception) {
            $attempt->markFailed($exception->getMessage());
            $warnings[] = 'Rozpoznanie zdjęcia nie powiodło się, ale odczyt został zapisany.';
            $topCandidate = null;
        } catch (\Throwable $exception) {
            $attempt->markFailed('Nie udało się przeanalizować zdjęcia.');
            $warnings[] = 'Rozpoznanie zdjęcia nie powiodło się, ale odczyt został zapisany.';
            $topCandidate = null;
        }

        $this->entityManager->persist($storedPhoto);
        $this->entityManager->persist($attempt);

        return [$topCandidate, array_values(array_filter($warnings))];
    }
}
