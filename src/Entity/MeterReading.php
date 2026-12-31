<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\MeterReadingStatus;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'meter_reading')]
#[ORM\Index(name: 'idx_meter_reading_register_measured', columns: ['register_id', 'measured_at'])]
#[ORM\Index(name: 'idx_meter_reading_session', columns: ['session_id'])]
#[ORM\Index(name: 'idx_meter_reading_status', columns: ['status'])]
final class MeterReading
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: MeterRegister::class, inversedBy: 'readings')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private MeterRegister $register;

    #[ORM\ManyToOne(targetEntity: ReadingSession::class, inversedBy: 'readings')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ReadingSession $session;

    #[ORM\ManyToOne(targetEntity: MeterPhoto::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?MeterPhoto $photo;

    #[ORM\OneToOne(targetEntity: RecognitionCandidate::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?RecognitionCandidate $recognitionCandidate = null;

    #[ORM\Column(enumType: MeterReadingStatus::class)]
    private MeterReadingStatus $status = MeterReadingStatus::NeedsReview;

    #[ORM\Column(type: 'decimal', precision: 20, scale: 6, nullable: true)]
    private ?string $recognizedValue = null;

    #[ORM\Column(type: 'decimal', precision: 5, scale: 4, nullable: true)]
    private ?string $recognizedConfidence = null;

    #[ORM\Column(type: 'decimal', precision: 20, scale: 6, nullable: true)]
    private ?string $confirmedValue = null;

    #[ORM\Column]
    private bool $wasCorrected = false;

    #[ORM\Column]
    private \DateTimeImmutable $measuredAt;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $confirmedById = null;

    public function __construct(
        MeterRegister $register,
        ?ReadingSession $session,
        ?MeterPhoto $photo,
        \DateTimeImmutable $measuredAt,
    ) {
        $this->register = $register;
        $this->session = $session;
        $this->photo = $photo;
        $this->measuredAt = $measuredAt;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRegister(): MeterRegister
    {
        return $this->register;
    }

    public function getSession(): ?ReadingSession
    {
        return $this->session;
    }

    public function assignSession(ReadingSession $session): void
    {
        $this->session = $session;
        $session->addReading($this);
    }

    public function getPhoto(): ?MeterPhoto
    {
        return $this->photo;
    }

    public function canEditPhoto(): bool
    {
        $owner = $this->register->getMeter()->getOwnerId();

        return $this->session?->isOpen()
            && $this->session->getOwnerId() === $owner
            && in_array($this->status, [MeterReadingStatus::NeedsReview, MeterReadingStatus::Confirmed], true)
            && $this->photo !== null
            && $this->photo->getOwnerId() === $owner
            && $this->photo->getRegister() === $this->register
            && $this->photo->getSession() === $this->session;
    }

    public function canReplacePhoto(): bool
    {
        return $this->canEditPhoto()
            && $this->status === MeterReadingStatus::NeedsReview
            && $this->confirmedValue === null;
    }

    public function applyCrop(MeterPhoto $photo, ?RecognitionCandidate $candidate): void
    {
        if (!$this->canEditPhoto()
            || $photo->getOriginalPhoto() !== ($this->photo->getOriginalPhoto() ?? $this->photo)
            || ($candidate !== null && $candidate->getAttempt()->getPhoto() !== $photo)
        ) {
            throw new \DomainException('Nie można zmienić zdjęcia tego odczytu.');
        }

        $this->photo = $photo;
        // A new crop is only a suggestion when the reading already has a value.
        if ($this->canReplacePhoto() && $this->recognizedValue === null && $candidate !== null) {
            $this->setRecognitionCandidate($candidate);
        }
    }

    public function replacePhoto(MeterPhoto $photo, ?RecognitionCandidate $candidate): void
    {
        if (!$this->canReplacePhoto()
            || $photo->getRegister() !== $this->register
            || $photo->getSession() !== $this->session
            || $photo->getOwnerId() !== $this->register->getMeter()->getOwnerId()
            || ($candidate !== null && $candidate->getAttempt()->getPhoto() !== $photo)
        ) {
            throw new \DomainException('Nie można zmienić zdjęcia tego odczytu.');
        }

        $this->photo = $photo;
        $this->recognitionCandidate = $candidate;
        $this->recognizedValue = $candidate?->getNormalizedValue();
        $this->recognizedConfidence = $candidate?->getConfidence();
    }

    public function getRecognitionCandidate(): ?RecognitionCandidate
    {
        return $this->recognitionCandidate;
    }

    public function getStatus(): MeterReadingStatus
    {
        return $this->status;
    }

    public function setRecognitionCandidate(RecognitionCandidate $candidate): void
    {
        $this->recognitionCandidate = $candidate;
        $this->recognizedValue = $candidate->getNormalizedValue();
        $this->recognizedConfidence = $candidate->getConfidence();
        $this->status = MeterReadingStatus::NeedsReview;
    }

    public function confirm(string $confirmedValue, string $confirmedById): void
    {
        $this->confirmedValue = $confirmedValue;
        $this->confirmedById = $confirmedById;
        $this->confirmedAt = new \DateTimeImmutable();
        $this->wasCorrected = $this->recognizedValue !== null && $this->recognizedValue !== $confirmedValue;
        $this->status = MeterReadingStatus::Confirmed;
    }

    public function updateConfirmedReading(string $confirmedValue, \DateTimeImmutable $measuredAt, string $confirmedById): void
    {
        $this->confirmedValue = $confirmedValue;
        $this->measuredAt = $measuredAt;
        $this->confirmedById = $confirmedById;
        $this->confirmedAt = new \DateTimeImmutable();
        $this->wasCorrected = $this->recognizedValue !== null && $this->recognizedValue !== $confirmedValue;
        $this->status = MeterReadingStatus::Confirmed;
    }

    public function getRecognizedValue(): ?string
    {
        return $this->recognizedValue;
    }

    public function getRecognizedConfidence(): ?string
    {
        return $this->recognizedConfidence;
    }

    public function getConfirmedValue(): ?string
    {
        return $this->confirmedValue;
    }

    public function getConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function getConfirmedById(): ?string
    {
        return $this->confirmedById;
    }

    public function wasCorrected(): bool
    {
        return $this->wasCorrected;
    }

    public function getMeasuredAt(): \DateTimeImmutable
    {
        return $this->measuredAt;
    }
}
