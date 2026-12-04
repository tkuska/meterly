<?php

declare(strict_types=1);

namespace App\Form\Model;

use App\Entity\Meter;
use App\Enum\MeterUnit;
use App\Enum\UtilityType;
use Symfony\Component\Validator\Constraints as Assert;

final class MeterFormModel
{
    #[Assert\NotBlank(message: 'Podaj nazwę licznika.')]
    #[Assert\Length(max: 160, maxMessage: 'Nazwa licznika może mieć maksymalnie {{ limit }} znaków.')]
    public string $name = '';

    #[Assert\NotNull(message: 'Wybierz medium.')]
    public UtilityType $utilityType = UtilityType::Water;

    #[Assert\Length(max: 120, maxMessage: 'Numer seryjny może mieć maksymalnie {{ limit }} znaków.')]
    public ?string $serialNumber = null;

    #[Assert\NotNull(message: 'Wybierz jednostkę pierwszego rejestru.')]
    public MeterUnit $unit = MeterUnit::CubicMeter;

    public bool $isHiddenInConsumption = false;

    public static function fromMeter(Meter $meter): self
    {
        $model = new self();
        $model->name = $meter->getName();
        $model->utilityType = $meter->getUtilityType();
        $model->serialNumber = $meter->getSerialNumber();

        return $model;
    }
}
