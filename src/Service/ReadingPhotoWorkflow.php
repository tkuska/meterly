<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\RecognitionAttempt;
use App\Entity\RecognitionCandidate;
use App\Service\Recognition\RecognitionCrop;
use App\Service\Recognition\MeterReadingRecognizerInterface;
use App\Service\Recognition\RecognitionServiceException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class ReadingPhotoWorkflow
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MeterPhotoStorage $photoStorage,
        private MeterReadingRecognizerInterface $recognizer,
        private ReadingSessionManager $readingSessionManager,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
    }

    /**
     * @return array{reading: MeterReading, warnings: list<string>}
     */
    public function createReadingFromPhoto(MeterRegister $register, UploadedFile $photo, \DateTimeImmutable $measuredAt, string $ownerId, ?RecognitionCrop $recognitionCrop = null): array
    {
        $this->entityManager->beginTransaction();

        try {
            $session = $this->readingSessionManager->ensureOpenSession($ownerId);
            if (!$session instanceof \App\Entity\ReadingSession) {
                throw new \RuntimeException('Brak aktywnej sesji odczytów.');
            }

            $storedPhoto = $this->photoStorage->store(
                $photo,
                $ownerId,
                $register,
                $session,
                $recognitionCrop,
            );
            $attempt = new RecognitionAttempt($storedPhoto);
            $attempt->markProcessing();

            $warnings = [];
            $topCandidate = null;

            try {
                $absolutePath = $this->absolutePhotoPath($storedPhoto->getStoragePath());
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

            $reading = new MeterReading($register, null, $storedPhoto, $measuredAt);
            if (isset($topCandidate) && $topCandidate instanceof RecognitionCandidate) {
                $reading->setRecognitionCandidate($topCandidate);
            }

            $this->readingSessionManager->attachReadingToSession($reading, $ownerId, false);
            $this->entityManager->persist($storedPhoto);
            $this->entityManager->persist($attempt);
            $this->entityManager->persist($reading);

            $this->entityManager->flush();
            $this->entityManager->commit();

            return [
                'reading' => $reading,
                'warnings' => array_values(array_filter($warnings)),
            ];
        } catch (\Throwable $throwable) {
            $this->entityManager->rollback();
            throw $throwable;
        }
    }

    private function absolutePhotoPath(string $storagePath): string
    {
        return $this->projectDir.'/public/'.$storagePath;
    }

}
