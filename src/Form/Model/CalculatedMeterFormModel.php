<?php

declare(strict_types=1);

namespace App\Form\Model;

use App\Entity\CalculatedMeter;
use App\Entity\CalculatedMeterComponent;
use App\Entity\MeterRegister;
use App\Enum\MeterUnit;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class CalculatedMeterFormModel
{
    #[Assert\NotBlank(message: 'Podaj nazwę licznika wirtualnego.')]
    #[Assert\Length(max: 160, maxMessage: 'Nazwa licznika wirtualnego może mieć maksymalnie {{ limit }} znaków.')]
    public string $name = '';

    #[Assert\NotNull(message: 'Wybierz jednostkę.')]
    public MeterUnit $unit = MeterUnit::CubicMeter;

    #[Assert\Range(notInRangeMessage: 'Liczba miejsc po przecinku musi być z zakresu od {{ min }} do {{ max }}.', min: 0, max: 6)]
    public int $scale = 3;

    public bool $isActive = true;

    public bool $isHiddenInConsumption = false;

    /**
     * @var list<MeterRegister>
     */
    public array $positiveSourceIds = [];

    /**
     * @var list<MeterRegister>
     */
    public array $negativeSourceIds = [];

    public static function fromCalculatedMeter(CalculatedMeter $meter): self
    {
        $model = new self();
        $model->name = $meter->getName();
        $model->unit = $meter->getUnit();
        $model->scale = $meter->getScale();
        $model->isActive = $meter->isActive();
        $model->isHiddenInConsumption = $meter->isHiddenInConsumption();

        foreach ($meter->getComponents() as $component) {
            if (!$component instanceof CalculatedMeterComponent || !$component->hasSourceRegister()) {
                continue;
            }

            $register = $component->getSourceRegister();
            if (!$register instanceof MeterRegister) {
                continue;
            }

            if ($component->getCoefficient() === '1.000000') {
                $model->positiveSourceIds[] = $register;
            }

            if ($component->getCoefficient() === '-1.000000') {
                $model->negativeSourceIds[] = $register;
            }
        }

        return $model;
    }

    #[Assert\Callback]
    public function validateComponents(ExecutionContextInterface $context): void
    {
        if ($this->positiveSourceIds === [] && $this->negativeSourceIds === []) {
            $this->addComponentViolation($context, 'Wirtualny licznik musi mieć przynajmniej jeden komponent.');

            return;
        }

        $positiveIds = $this->registerIds($this->positiveSourceIds);
        $negativeIds = $this->registerIds($this->negativeSourceIds);
        if (array_intersect($positiveIds, $negativeIds) !== []) {
            $this->addComponentViolation($context, 'Ten sam rejestr nie może być jednocześnie dodatni i ujemny.');
        }

        $utilityType = null;
        foreach (array_merge($this->positiveSourceIds, $this->negativeSourceIds) as $register) {
            if (!$register instanceof MeterRegister) {
                continue;
            }

            if ($register->getUnit() !== $this->unit) {
                $this->addComponentViolation($context, 'Wszystkie komponenty muszą mieć taką samą jednostkę jak licznik wirtualny.');

                return;
            }

            $currentUtilityType = $register->getMeter()->getUtilityType();
            if ($utilityType === null) {
                $utilityType = $currentUtilityType;
                continue;
            }

            if ($currentUtilityType !== $utilityType) {
                $this->addComponentViolation($context, 'Wszystkie komponenty muszą należeć do jednego medium.');

                return;
            }
        }
    }

    /**
     * @param list<MeterRegister> $registers
     *
     * @return list<int>
     */
    private function registerIds(array $registers): array
    {
        $ids = [];

        foreach ($registers as $register) {
            if ($register instanceof MeterRegister && $register->getId() !== null) {
                $ids[] = $register->getId();
            }
        }

        return array_values(array_unique($ids));
    }

    private function addComponentViolation(ExecutionContextInterface $context, string $message): void
    {
        $context->buildViolation($message)
            ->atPath('positiveSourceIds')
            ->addViolation();
        $context->buildViolation($message)
            ->atPath('negativeSourceIds')
            ->addViolation();
    }
}
