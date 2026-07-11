<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\MeterUnit;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'calculated_meter')]
#[ORM\Index(name: 'idx_calculated_meter_owner', columns: ['owner_id'])]
final class CalculatedMeter
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $ownerId;

    #[ORM\Column(length: 160)]
    private string $name;

    #[ORM\Column(enumType: MeterUnit::class)]
    private MeterUnit $unit;

    #[ORM\Column]
    private int $scale;

    #[ORM\Column]
    private bool $isActive = true;

    #[ORM\Column]
    private bool $isHiddenInConsumption = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @var Collection<int, CalculatedMeterComponent>
     */
    #[ORM\OneToMany(mappedBy: 'calculatedMeter', targetEntity: CalculatedMeterComponent::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $components;

    public function __construct(string $ownerId, string $name, MeterUnit $unit, int $scale = 3, bool $isHiddenInConsumption = false)
    {
        $this->ownerId = $ownerId;
        $this->name = $name;
        $this->unit = $unit;
        $this->scale = $scale;
        $this->isHiddenInConsumption = $isHiddenInConsumption;
        $this->createdAt = new \DateTimeImmutable();
        $this->components = new ArrayCollection();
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

    public function getUnit(): MeterUnit
    {
        return $this->unit;
    }

    public function getScale(): int
    {
        return $this->scale;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    public function setUnit(MeterUnit $unit): void
    {
        $this->unit = $unit;
    }

    public function updateDetails(string $name, MeterUnit $unit, int $scale, bool $isActive, bool $isHiddenInConsumption): void
    {
        $this->name = $name;
        $this->unit = $unit;
        $this->scale = $scale;
        $this->isActive = $isActive;
        $this->isHiddenInConsumption = $isHiddenInConsumption;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function isHiddenInConsumption(): bool
    {
        return $this->isHiddenInConsumption;
    }

    public function activate(): void
    {
        $this->isActive = true;
    }

    public function deactivate(): void
    {
        $this->isActive = false;
    }

    public function addComponent(CalculatedMeterComponent $component): void
    {
        if (!$this->components->contains($component)) {
            $this->components->add($component);
            $component->setCalculatedMeter($this);
        }
    }

    public function removeComponent(CalculatedMeterComponent $component): void
    {
        $this->components->removeElement($component);
    }

    public function clearComponents(): void
    {
        foreach ($this->components->toArray() as $component) {
            $this->components->removeElement($component);
        }
    }

    /**
     * @return Collection<int, CalculatedMeterComponent>
     */
    public function getComponents(): Collection
    {
        return $this->components;
    }
}
