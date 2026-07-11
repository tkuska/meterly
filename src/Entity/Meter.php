<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\UtilityType;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'meter')]
#[ORM\Index(name: 'idx_meter_owner', columns: ['owner_id'])]
final class Meter
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $ownerId;

    #[ORM\Column(length: 160)]
    private string $name;

    #[ORM\Column(enumType: UtilityType::class)]
    private UtilityType $utilityType;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $serialNumber = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /**
     * @var Collection<int, MeterRegister>
     */
    #[ORM\OneToMany(mappedBy: 'meter', targetEntity: MeterRegister::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $registers;

    public function __construct(string $ownerId, string $name, UtilityType $utilityType)
    {
        $this->ownerId = $ownerId;
        $this->name = $name;
        $this->utilityType = $utilityType;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
        $this->registers = new ArrayCollection();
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

    public function rename(string $name): void
    {
        $this->name = $name;
        $this->touch();
    }

    public function getUtilityType(): UtilityType
    {
        return $this->utilityType;
    }

    public function updateDetails(string $name, UtilityType $utilityType, ?string $serialNumber): void
    {
        $this->name = $name;
        $this->utilityType = $utilityType;
        $this->serialNumber = $serialNumber;
        $this->touch();
    }

    public function getSerialNumber(): ?string
    {
        return $this->serialNumber;
    }

    public function setSerialNumber(?string $serialNumber): void
    {
        $this->serialNumber = $serialNumber;
        $this->touch();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @return Collection<int, MeterRegister>
     */
    public function getRegisters(): Collection
    {
        return $this->registers;
    }

    public function addRegister(MeterRegister $register): void
    {
        if (!$this->registers->contains($register)) {
            $this->registers->add($register);
            $register->setMeter($this);
            $this->touch();
        }
    }

    public function removeRegister(MeterRegister $register): void
    {
        if ($this->registers->removeElement($register)) {
            $this->touch();
        }
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
