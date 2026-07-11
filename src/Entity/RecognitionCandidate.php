<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'recognition_candidate')]
#[ORM\Index(name: 'idx_recognition_candidate_attempt', columns: ['attempt_id'])]
final class RecognitionCandidate
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: RecognitionAttempt::class, inversedBy: 'candidates')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private RecognitionAttempt $attempt;

    #[ORM\Column(length: 80)]
    private string $rawValue;

    #[ORM\Column(type: 'decimal', precision: 20, scale: 6)]
    private string $normalizedValue;

    #[ORM\Column(type: 'decimal', precision: 5, scale: 4, nullable: true)]
    private ?string $confidence = null;

    #[ORM\Column(name: 'candidate_rank')]
    private int $rank;

    public function __construct(RecognitionAttempt $attempt, string $rawValue, string $normalizedValue, ?string $confidence, int $rank)
    {
        $this->attempt = $attempt;
        $this->rawValue = $rawValue;
        $this->normalizedValue = $normalizedValue;
        $this->confidence = $confidence;
        $this->rank = $rank;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAttempt(): RecognitionAttempt
    {
        return $this->attempt;
    }

    public function setAttempt(RecognitionAttempt $attempt): void
    {
        $this->attempt = $attempt;
    }

    public function getRawValue(): string
    {
        return $this->rawValue;
    }

    public function getNormalizedValue(): string
    {
        return $this->normalizedValue;
    }

    public function getConfidence(): ?string
    {
        return $this->confidence;
    }

    public function getRank(): int
    {
        return $this->rank;
    }
}
