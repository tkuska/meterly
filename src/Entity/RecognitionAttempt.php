<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\RecognitionAttemptStatus;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'recognition_attempt')]
#[ORM\Index(name: 'idx_recognition_attempt_photo', columns: ['photo_id'])]
#[ORM\Index(name: 'idx_recognition_attempt_status', columns: ['status'])]
final class RecognitionAttempt
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: MeterPhoto::class, inversedBy: 'recognitionAttempts')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private MeterPhoto $photo;

    #[ORM\Column(enumType: RecognitionAttemptStatus::class)]
    private RecognitionAttemptStatus $status = RecognitionAttemptStatus::Pending;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $provider = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $modelName = null;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $modelVersion = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $rawResult = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $errorMessage = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /**
     * @var Collection<int, RecognitionCandidate>
     */
    #[ORM\OneToMany(mappedBy: 'attempt', targetEntity: RecognitionCandidate::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['rank' => 'ASC'])]
    private Collection $candidates;

    public function __construct(MeterPhoto $photo)
    {
        $this->photo = $photo;
        $this->createdAt = new \DateTimeImmutable();
        $this->candidates = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPhoto(): MeterPhoto
    {
        return $this->photo;
    }

    public function getStatus(): RecognitionAttemptStatus
    {
        return $this->status;
    }

    public function getProvider(): ?string
    {
        return $this->provider;
    }

    public function getModelName(): ?string
    {
        return $this->modelName;
    }

    public function getModelVersion(): ?string
    {
        return $this->modelVersion;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getRawResult(): ?array
    {
        return $this->rawResult;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function markProcessing(): void
    {
        $this->status = RecognitionAttemptStatus::Processing;
        $this->startedAt = new \DateTimeImmutable();
    }

    /**
     * @param array<string, mixed>|null $rawResult
     */
    public function markSucceeded(?string $provider, ?string $modelName, ?string $modelVersion, ?array $rawResult): void
    {
        $this->status = RecognitionAttemptStatus::Succeeded;
        $this->provider = $provider;
        $this->modelName = $modelName;
        $this->modelVersion = $modelVersion;
        $this->rawResult = $rawResult;
        $this->finishedAt = new \DateTimeImmutable();
    }

    public function markFailed(string $errorMessage): void
    {
        $this->status = RecognitionAttemptStatus::Failed;
        $this->errorMessage = $errorMessage;
        $this->finishedAt = new \DateTimeImmutable();
    }

    public function addCandidate(RecognitionCandidate $candidate): void
    {
        if (!$this->candidates->contains($candidate)) {
            $this->candidates->add($candidate);
            $candidate->setAttempt($this);
        }
    }

    /**
     * @return Collection<int, RecognitionCandidate>
     */
    public function getCandidates(): Collection
    {
        return $this->candidates;
    }
}
