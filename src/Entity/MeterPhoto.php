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
#[ORM\Index(name: 'idx_meter_photo_original', columns: ['original_photo_id'])]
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

    #[ORM\Column(nullable: true)]
    private ?int $recognitionAreaLeft = null;

    #[ORM\Column(nullable: true)]
    private ?int $recognitionAreaTop = null;

    #[ORM\Column(nullable: true)]
    private ?int $recognitionAreaWidth = null;

    #[ORM\Column(nullable: true)]
    private ?int $recognitionAreaHeight = null;

    #[ORM\ManyToOne(targetEntity: self::class, cascade: ['persist'])]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?self $originalPhoto;

    #[ORM\Column(options: ['default' => 0])]
    private int $rotation = 0;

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
        ?int $recognitionAreaLeft = null,
        ?int $recognitionAreaTop = null,
        ?int $recognitionAreaWidth = null,
        ?int $recognitionAreaHeight = null,
        ?self $originalPhoto = null,
    ) {
        if ($originalPhoto !== null && ($originalPhoto->getOriginalPhoto() !== null
            || $originalPhoto->getOwnerId() !== $ownerId || $originalPhoto->getRegister() !== $register
            || $originalPhoto->getSession() !== $session)) {
            throw new \DomainException('Nieprawidłowe zdjęcie źródłowe.');
        }

        $this->ownerId = $ownerId;
        $this->register = $register;
        $this->session = $session;
        $this->storagePath = $storagePath;
        $this->mimeType = $mimeType;
        $this->size = $size;
        $this->sha256 = $sha256;
        $this->recognitionAreaLeft = $recognitionAreaLeft;
        $this->recognitionAreaTop = $recognitionAreaTop;
        $this->recognitionAreaWidth = $recognitionAreaWidth;
        $this->recognitionAreaHeight = $recognitionAreaHeight;
        $this->originalPhoto = $originalPhoto;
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

    public function getRecognitionAreaLeft(): ?int
    {
        return $this->recognitionAreaLeft;
    }

    public function getRecognitionAreaTop(): ?int
    {
        return $this->recognitionAreaTop;
    }

    public function getRecognitionAreaWidth(): ?int
    {
        return $this->recognitionAreaWidth;
    }

    public function getRecognitionAreaHeight(): ?int
    {
        return $this->recognitionAreaHeight;
    }

    public function getOriginalPhoto(): ?self
    {
        return $this->originalPhoto;
    }

    public function canRestoreOriginal(): bool
    {
        return $this->originalPhoto !== null && $this->sha256 !== $this->originalPhoto->getSha256();
    }

    public function hasOriginalCrop(): bool
    {
        // Old rotated versions used a different coordinate system.
        return $this->originalPhoto !== null && $this->rotation === 0 && $this->hasRecognitionArea();
    }

    public function hasRecognitionArea(): bool
    {
        return $this->recognitionAreaLeft !== null
            && $this->recognitionAreaTop !== null
            && $this->recognitionAreaWidth !== null
            && $this->recognitionAreaHeight !== null;
    }
}
