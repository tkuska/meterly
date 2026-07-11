<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'meter_photo')]
#[ORM\Index(name: 'idx_meter_photo_owner', columns: ['owner_id'])]
#[ORM\Index(name: 'idx_meter_photo_register', columns: ['register_id'])]
final class MeterPhoto
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $ownerId;

    #[ORM\ManyToOne(targetEntity: MeterRegister::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private MeterRegister $register;

    #[ORM\ManyToOne(targetEntity: ReadingSession::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ReadingSession $session;

    #[ORM\Column(length: 512)]
    private string $storagePath;

    #[ORM\Column(length: 120)]
    private string $mimeType;

    #[ORM\Column]
    private int $size;

    #[ORM\Column(length: 64)]
    private string $sha256;

    #[ORM\Column]
    private \DateTimeImmutable $uploadedAt;

    /**
     * @var Collection<int, RecognitionAttempt>
     */
    #[ORM\OneToMany(mappedBy: 'photo', targetEntity: RecognitionAttempt::class)]
    private Collection $recognitionAttempts;

    public function __construct(
        string $ownerId,
        MeterRegister $register,
        ?ReadingSession $session,
        string $storagePath,
        string $mimeType,
        int $size,
        string $sha256,
    ) {
        $this->ownerId = $ownerId;
        $this->register = $register;
        $this->session = $session;
        $this->storagePath = $storagePath;
        $this->mimeType = $mimeType;
        $this->size = $size;
        $this->sha256 = $sha256;
        $this->uploadedAt = new \DateTimeImmutable();
        $this->recognitionAttempts = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwnerId(): string
    {
        return $this->ownerId;
    }

    public function getRegister(): MeterRegister
    {
        return $this->register;
    }

    public function getSession(): ?ReadingSession
    {
        return $this->session;
    }

    public function getStoragePath(): string
    {
        return $this->storagePath;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function getUploadedAt(): \DateTimeImmutable
    {
        return $this->uploadedAt;
    }
}
