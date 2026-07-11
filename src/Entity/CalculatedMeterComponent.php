<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'calculated_meter_component')]
#[ORM\Index(name: 'idx_calculated_meter_component_calculated', columns: ['calculated_meter_id'])]
final class CalculatedMeterComponent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: CalculatedMeter::class, inversedBy: 'components')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CalculatedMeter $calculatedMeter;

    #[ORM\ManyToOne(targetEntity: MeterRegister::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?MeterRegister $sourceRegister = null;

    #[ORM\ManyToOne(targetEntity: CalculatedMeter::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?CalculatedMeter $sourceCalculatedMeter = null;

    #[ORM\Column(type: 'decimal', precision: 12, scale: 6)]
    private string $coefficient;

    #[ORM\Column(name: 'component_position')]
    private int $position;

    public function __construct(
        CalculatedMeter $calculatedMeter,
        ?MeterRegister $sourceRegister,
        ?CalculatedMeter $sourceCalculatedMeter,
        string $coefficient,
        int $position,
    ) {
        $this->calculatedMeter = $calculatedMeter;
        $this->sourceRegister = $sourceRegister;
        $this->sourceCalculatedMeter = $sourceCalculatedMeter;
        $this->coefficient = $coefficient;
        $this->position = $position;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setCalculatedMeter(CalculatedMeter $calculatedMeter): void
    {
        $this->calculatedMeter = $calculatedMeter;
    }

    public function getSourceRegister(): ?MeterRegister
    {
        return $this->sourceRegister;
    }

    public function hasSourceRegister(): bool
    {
        return $this->sourceRegister instanceof MeterRegister;
    }

    public function getSourceCalculatedMeter(): ?CalculatedMeter
    {
        return $this->sourceCalculatedMeter;
    }

    public function hasSourceCalculatedMeter(): bool
    {
        return $this->sourceCalculatedMeter instanceof CalculatedMeter;
    }

    public function getCoefficient(): string
    {
        return $this->coefficient;
    }

    public function getPosition(): int
    {
        return $this->position;
    }
}
