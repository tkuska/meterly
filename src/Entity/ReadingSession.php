<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\MeterReadingStatus;
use App\Enum\ReadingSessionStatus;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'reading_session')]
#[ORM\Index(name: 'idx_reading_session_owner', columns: ['owner_id'])]
#[ORM\Index(name: 'idx_reading_session_status', columns: ['status'])]
final class ReadingSession
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $ownerId;

    #[ORM\Column(length: 160)]
    private string $name;

    #[ORM\Column(enumType: ReadingSessionStatus::class)]
    private ReadingSessionStatus $status = ReadingSessionStatus::Open;

    #[ORM\Column]
    private int $expectedReadingCount;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $periodStart = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $periodEnd = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @var Collection<int, MeterReading>
     */
    #[ORM\OneToMany(mappedBy: 'session', targetEntity: MeterReading::class)]
    private Collection $readings;

    public function __construct(string $ownerId, string $name, int $expectedReadingCount)
    {
        $this->ownerId = $ownerId;
        $this->name = $name;
        $this->expectedReadingCount = $expectedReadingCount;
        $this->createdAt = new \DateTimeImmutable();
        $this->readings = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwnerId(): string
    {
        return $this->ownerId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getStatus(): ReadingSessionStatus
    {
        return $this->status;
    }

    public function getExpectedReadingCount(): int
    {
        return $this->expectedReadingCount;
    }

    public function setExpectedReadingCount(int $expectedReadingCount): void
    {
        $this->expectedReadingCount = max(0, $expectedReadingCount);
    }

    public function getPeriodStart(): ?\DateTimeImmutable
    {
        return $this->periodStart;
    }

    public function getPeriodEnd(): ?\DateTimeImmutable
    {
        return $this->periodEnd;
    }

    public function getClosedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @return Collection<int, MeterReading>
     */
    public function getReadings(): Collection
    {
        return $this->readings;
    }

    public function getConfirmedReadingCount(): int
    {
        return $this->readings->filter(static fn (MeterReading $reading): bool =>
            $reading->getRegister()->isActive() && $reading->getStatus() === MeterReadingStatus::Confirmed
        )->count();
    }

    public function hasAllReadingsConfirmed(): bool
    {
        return !$this->readings->isEmpty() && $this->getConfirmedReadingCount() >= $this->expectedReadingCount;
    }

    public function isOpen(): bool
    {
        return $this->status === ReadingSessionStatus::Open;
    }

    public function isClosed(): bool
    {
        return $this->status === ReadingSessionStatus::Closed;
    }

    public function isIncomplete(): bool
    {
        return $this->status === ReadingSessionStatus::Incomplete;
    }

    public function closeComplete(?\DateTimeImmutable $periodStart = null, ?\DateTimeImmutable $periodEnd = null): void
    {
        $this->status = ReadingSessionStatus::Closed;
        $this->closedAt = new \DateTimeImmutable();
        $this->periodStart = $periodStart;
        $this->periodEnd = $periodEnd;
    }

    public function closeIncomplete(?\DateTimeImmutable $periodStart = null, ?\DateTimeImmutable $periodEnd = null): void
    {
        $this->status = ReadingSessionStatus::Incomplete;
        $this->closedAt = new \DateTimeImmutable();
        $this->periodStart = $periodStart;
        $this->periodEnd = $periodEnd;
    }

    public function reopen(): void
    {
        $this->status = ReadingSessionStatus::Open;
        $this->closedAt = null;
        $this->periodStart = null;
        $this->periodEnd = null;
    }

    public function addReading(MeterReading $reading): void
    {
        if (!$this->readings->contains($reading)) {
            $this->readings->add($reading);
        }
    }

    public function removeReading(MeterReading $reading): void
    {
        $this->readings->removeElement($reading);
    }
}
