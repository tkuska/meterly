<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\MeterRegisterKind;
use App\Enum\MeterUnit;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'meter_register')]
#[ORM\Index(name: 'idx_meter_register_meter', columns: ['meter_id'])]
final class MeterRegister
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Meter::class, inversedBy: 'registers')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Meter $meter;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(enumType: MeterUnit::class)]
    private MeterUnit $unit;

    #[ORM\Column]
    private int $scale;

    #[ORM\Column(enumType: MeterRegisterKind::class)]
    private MeterRegisterKind $kind;

    #[ORM\Column]
    private bool $isActive = true;

    #[ORM\Column]
    private bool $isHiddenInConsumption = false;

    /**
     * @var Collection<int, MeterReading>
     */
    #[ORM\OneToMany(mappedBy: 'register', targetEntity: MeterReading::class)]
    #[ORM\OrderBy(['measuredAt' => 'DESC', 'id' => 'DESC'])]
    private Collection $readings;

    public function __construct(
        Meter $meter,
        string $name,
        MeterUnit $unit,
        int $scale = 3,
        MeterRegisterKind $kind = MeterRegisterKind::General,
        bool $isHiddenInConsumption = false,
    )
    {
        $this->meter = $meter;
        $this->name = $name;
        $this->unit = $unit;
        $this->scale = $scale;
        $this->kind = $kind;
        $this->isHiddenInConsumption = $isHiddenInConsumption;
        $this->readings = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMeter(): Meter
    {
        return $this->meter;
    }

    public function setMeter(Meter $meter): void
    {
        $this->meter = $meter;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    public function getUnit(): MeterUnit
    {
        return $this->unit;
    }

    public function getScale(): int
    {
        return $this->scale;
    }

    public function getKind(): MeterRegisterKind
    {
        return $this->kind;
    }

    public function updateDetails(string $name, MeterUnit $unit, int $scale, MeterRegisterKind $kind, bool $isActive, bool $isHiddenInConsumption): void
    {
        $this->name = $name;
        $this->unit = $unit;
        $this->scale = $scale;
        $this->kind = $kind;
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

    public function deactivate(): void
    {
        $this->isActive = false;
    }

    public function activate(): void
    {
        $this->isActive = true;
    }

    /**
     * @return Collection<int, MeterReading>
     */
    public function getReadings(): Collection
    {
        return $this->readings;
    }

}
