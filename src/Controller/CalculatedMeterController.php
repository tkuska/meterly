<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CalculatedMeter;
use App\Entity\CalculatedMeterComponent;
use App\Entity\Meter;
use App\Entity\MeterRegister;
use App\Enum\MeterUnit;
use App\Enum\UtilityType;
use App\Service\UtilityTypeGrouping;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

#[Route('/virtual-meters')]
final class CalculatedMeterController extends AbstractController
{
    public function __construct(private readonly UtilityTypeGrouping $utilityTypeGrouping)
    {
    }

    #[Route('', name: 'app_calculated_meter_index', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager): Response
    {
        $calculatedMeters = $entityManager->getRepository(CalculatedMeter::class)->findBy(
            ['ownerId' => $this->ownerId()],
            ['name' => 'ASC', 'id' => 'ASC'],
        );

        return $this->render('calculated_meter/index.html.twig', [
            'calculated_meters' => $calculatedMeters,
        ]);
    }

    #[Route('/new', name: 'app_calculated_meter_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        if ($request->isMethod('POST')) {
            $this->denyUnlessValidCsrf('calculated_meter_form', (string) $request->request->get('_token'));
            $positiveIds = $this->sourceIds($request, 'positiveSourceIds');
            $negativeIds = $this->sourceIds($request, 'negativeSourceIds');
            $name = $this->requiredString($request, 'name');
            $unit = $this->meterUnit($request);
            $scale = $this->intValue($request, 'scale');
            $isHiddenInConsumption = $request->request->getBoolean('isHiddenInConsumption');
            $meter = new CalculatedMeter($this->ownerId(), $name, $unit, $scale, $isHiddenInConsumption);

            if ($positiveIds === [] && $negativeIds === []) {
                return $this->renderForm($entityManager, null, [
                    'name' => $name,
                    'unit' => $unit->value,
                    'scale' => $scale,
                    'isHiddenInConsumption' => $isHiddenInConsumption,
                    'selected_positive_ids' => $positiveIds,
                    'selected_negative_ids' => $negativeIds,
                ], [
                    'positiveSourceIds' => ['Wirtualny licznik musi mieć przynajmniej jeden komponent.'],
                    'negativeSourceIds' => ['Wirtualny licznik musi mieć przynajmniej jeden komponent.'],
                ]);
            }

            if ($this->hasOverlap($positiveIds, $negativeIds)) {
                return $this->renderForm($entityManager, null, [
                    'name' => $name,
                    'unit' => $unit->value,
                    'scale' => $scale,
                    'isHiddenInConsumption' => $isHiddenInConsumption,
                    'selected_positive_ids' => $positiveIds,
                    'selected_negative_ids' => $negativeIds,
                ], [
                    'positiveSourceIds' => ['Ten sam rejestr nie może być jednocześnie dodatni i ujemny.'],
                    'negativeSourceIds' => ['Ten sam rejestr nie może być jednocześnie dodatni i ujemny.'],
                ]);
            }

            $sources = $this->ownedRegistersByIds($entityManager, array_merge($positiveIds, $negativeIds));
            if ($sources === []) {
                return $this->renderForm($entityManager, null, [
                    'name' => $name,
                    'unit' => $unit->value,
                    'scale' => $scale,
                    'isHiddenInConsumption' => $isHiddenInConsumption,
                    'selected_positive_ids' => $positiveIds,
                    'selected_negative_ids' => $negativeIds,
                ], [
                    'positiveSourceIds' => ['Nie znaleziono wskazanych rejestrów.'],
                    'negativeSourceIds' => ['Nie znaleziono wskazanych rejestrów.'],
                ]);
            }

            $utilityType = $this->sourceUtilityType($sources);
            if (!$utilityType instanceof UtilityType) {
                return $this->renderForm($entityManager, null, [
                    'name' => $name,
                    'unit' => $unit->value,
                    'scale' => $scale,
                    'isHiddenInConsumption' => $isHiddenInConsumption,
                    'selected_positive_ids' => $positiveIds,
                    'selected_negative_ids' => $negativeIds,
                ], [
                    'positiveSourceIds' => ['Wszystkie komponenty muszą należeć do jednego medium.'],
                    'negativeSourceIds' => ['Wszystkie komponenty muszą należeć do jednego medium.'],
                ]);
            }

            foreach ($sources as $source) {
                if ($source->getUnit() !== $meter->getUnit()) {
                    return $this->renderForm($entityManager, null, [
                        'name' => $name,
                        'unit' => $unit->value,
                        'scale' => $scale,
                        'selected_positive_ids' => $positiveIds,
                        'selected_negative_ids' => $negativeIds,
                    ], [
                        'positiveSourceIds' => ['Wszystkie komponenty muszą mieć taką samą jednostkę jak licznik wirtualny.'],
                        'negativeSourceIds' => ['Wszystkie komponenty muszą mieć taką samą jednostkę jak licznik wirtualny.'],
                    ]);
                }
            }

            $this->addSignedComponents($meter, $entityManager, $positiveIds, $negativeIds);
            $entityManager->persist($meter);
            $entityManager->flush();

            $this->addFlash('success', 'Licznik wirtualny został dodany.');

            return $this->redirectToRoute('app_calculated_meter_index');
        }

        return $this->renderForm($entityManager);
    }

    #[Route('/{id}/edit', name: 'app_calculated_meter_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(CalculatedMeter $calculatedMeter, Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->denyUnlessOwnedCalculatedMeter($calculatedMeter);

        if ($request->isMethod('POST')) {
            $this->denyUnlessValidCsrf('calculated_meter_form_'.$calculatedMeter->getId(), (string) $request->request->get('_token'));
            $positiveIds = $this->sourceIds($request, 'positiveSourceIds');
            $negativeIds = $this->sourceIds($request, 'negativeSourceIds');
            $name = $this->requiredString($request, 'name');
            $unit = $this->meterUnit($request);
            $scale = $this->intValue($request, 'scale');
            $isActive = $request->request->getBoolean('isActive');
            $isHiddenInConsumption = $request->request->getBoolean('isHiddenInConsumption');

            if ($positiveIds === [] && $negativeIds === []) {
                return $this->renderForm($entityManager, $calculatedMeter, [
                    'name' => $name,
                    'unit' => $unit->value,
                    'scale' => $scale,
                    'isActive' => $isActive,
                    'isHiddenInConsumption' => $isHiddenInConsumption,
                    'selected_positive_ids' => $positiveIds,
                    'selected_negative_ids' => $negativeIds,
                ], [
                    'positiveSourceIds' => ['Wirtualny licznik musi mieć przynajmniej jeden komponent.'],
                    'negativeSourceIds' => ['Wirtualny licznik musi mieć przynajmniej jeden komponent.'],
                ]);
            }

            if ($this->hasOverlap($positiveIds, $negativeIds)) {
                return $this->renderForm($entityManager, $calculatedMeter, [
                    'name' => $name,
                    'unit' => $unit->value,
                    'scale' => $scale,
                    'isActive' => $isActive,
                    'isHiddenInConsumption' => $isHiddenInConsumption,
                    'selected_positive_ids' => $positiveIds,
                    'selected_negative_ids' => $negativeIds,
                ], [
                    'positiveSourceIds' => ['Ten sam rejestr nie może być jednocześnie dodatni i ujemny.'],
                    'negativeSourceIds' => ['Ten sam rejestr nie może być jednocześnie dodatni i ujemny.'],
                ]);
            }

            $sources = $this->ownedRegistersByIds($entityManager, array_merge($positiveIds, $negativeIds));
            if ($sources === []) {
                return $this->renderForm($entityManager, $calculatedMeter, [
                    'name' => $name,
                    'unit' => $unit->value,
                    'scale' => $scale,
                    'isActive' => $isActive,
                    'isHiddenInConsumption' => $isHiddenInConsumption,
                    'selected_positive_ids' => $positiveIds,
                    'selected_negative_ids' => $negativeIds,
                ], [
                    'positiveSourceIds' => ['Nie znaleziono wskazanych rejestrów.'],
                    'negativeSourceIds' => ['Nie znaleziono wskazanych rejestrów.'],
                ]);
            }

            $utilityType = $this->sourceUtilityType($sources);
            if (!$utilityType instanceof UtilityType) {
                return $this->renderForm($entityManager, $calculatedMeter, [
                    'name' => $name,
                    'unit' => $unit->value,
                    'scale' => $scale,
                    'isActive' => $isActive,
                    'isHiddenInConsumption' => $isHiddenInConsumption,
                    'selected_positive_ids' => $positiveIds,
                    'selected_negative_ids' => $negativeIds,
                ], [
                    'positiveSourceIds' => ['Wszystkie komponenty muszą należeć do jednego medium.'],
                    'negativeSourceIds' => ['Wszystkie komponenty muszą należeć do jednego medium.'],
                ]);
            }

            $calculatedMeter->updateDetails($name, $unit, $scale, $isActive, $isHiddenInConsumption);
            $calculatedMeter->clearComponents();

            foreach ($sources as $source) {
                if ($source->getUnit() !== $calculatedMeter->getUnit()) {
                    return $this->renderForm($entityManager, $calculatedMeter, [
                        'name' => $name,
                        'unit' => $unit->value,
                        'scale' => $scale,
                        'isActive' => $isActive,
                        'selected_positive_ids' => $positiveIds,
                        'selected_negative_ids' => $negativeIds,
                    ], [
                        'positiveSourceIds' => ['Wszystkie komponenty muszą mieć taką samą jednostkę jak licznik wirtualny.'],
                        'negativeSourceIds' => ['Wszystkie komponenty muszą mieć taką samą jednostkę jak licznik wirtualny.'],
                    ]);
                }
            }

            $this->addSignedComponents($calculatedMeter, $entityManager, $positiveIds, $negativeIds);
            $entityManager->flush();

            $this->addFlash('success', 'Licznik wirtualny został zapisany.');

            return $this->redirectToRoute('app_calculated_meter_index');
        }

        return $this->renderForm($entityManager, $calculatedMeter);
    }

    #[Route('/{id}/delete', name: 'app_calculated_meter_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(CalculatedMeter $calculatedMeter, Request $request, EntityManagerInterface $entityManager): RedirectResponse
    {
        $this->denyUnlessOwnedCalculatedMeter($calculatedMeter);
        $this->denyUnlessValidCsrf('delete_calculated_meter_'.$calculatedMeter->getId(), (string) $request->request->get('_token'));

        $entityManager->remove($calculatedMeter);
        $entityManager->flush();

        $this->addFlash('success', 'Licznik wirtualny został usunięty.');

        return $this->redirectToRoute('app_calculated_meter_index');
    }

    /**
     * @return list<Meter>
     */
    private function ownedMeters(EntityManagerInterface $entityManager): array
    {
        return $entityManager->getRepository(Meter::class)->findBy(
            ['ownerId' => $this->ownerId()],
            ['name' => 'ASC', 'id' => 'ASC'],
        );
    }

    private function denyUnlessOwnedCalculatedMeter(CalculatedMeter $calculatedMeter): void
    {
        if ($calculatedMeter->getOwnerId() !== $this->ownerId()) {
            throw $this->createNotFoundException();
        }
    }

    private function ownerId(): string
    {
        $user = $this->getUser();

        if (!$user instanceof UserInterface) {
            throw $this->createAccessDeniedException();
        }

        return $user->getUserIdentifier();
    }

    private function requiredString(Request $request, string $name): string
    {
        $value = trim((string) $request->request->get($name));

        if ($value === '') {
            throw new BadRequestHttpException('Missing required field.');
        }

        return $value;
    }

    private function meterUnit(Request $request): MeterUnit
    {
        $unit = MeterUnit::tryFrom((string) $request->request->get('unit'));

        if (!$unit instanceof MeterUnit) {
            throw new BadRequestHttpException('Invalid meter unit.');
        }

        return $unit;
    }

    private function intValue(Request $request, string $name): int
    {
        $value = trim((string) $request->request->get($name));

        if ($value === '' || !preg_match('/^\d+$/', $value)) {
            throw new BadRequestHttpException('Invalid integer value.');
        }

        return (int) $value;
    }

    /**
     * @return list<int>
     */
    private function sourceIds(Request $request, string $field): array
    {
        $values = array_map('intval', (array) $request->request->all($field));

        return array_values(array_unique(array_filter($values, static fn (int $value): bool => $value > 0)));
    }

    /**
     * @return list<MeterRegister>
     */
    private function ownedRegistersByIds(EntityManagerInterface $entityManager, array $registerIds): array
    {
        $registerIds = array_values(array_unique(array_filter($registerIds, static fn (int $value): bool => $value > 0)));

        if ($registerIds === []) {
            return [];
        }

        $registers = $entityManager->getRepository(MeterRegister::class)->findBy(['id' => $registerIds]);

        return array_values(array_filter(
            $registers,
            fn (MeterRegister $register): bool => $register->getMeter()->getOwnerId() === $this->ownerId(),
        ));
    }

    private function hasOverlap(array $positiveIds, array $negativeIds): bool
    {
        return array_intersect($positiveIds, $negativeIds) !== [];
    }

    /**
     * @param list<MeterRegister> $sources
     */
    private function sourceUtilityType(array $sources): ?UtilityType
    {
        $utilityType = null;

        foreach ($sources as $source) {
            $current = $source->getMeter()->getUtilityType();

            if (!$utilityType instanceof UtilityType) {
                $utilityType = $current;
                continue;
            }

            if ($current !== $utilityType) {
                return null;
            }
        }

        return $utilityType;
    }

    private function addSignedComponents(CalculatedMeter $meter, EntityManagerInterface $entityManager, array $positiveIds, array $negativeIds): void
    {
        $registers = $entityManager->getRepository(MeterRegister::class)->findBy(['id' => array_values(array_unique(array_merge($positiveIds, $negativeIds)))]);
        $lookup = [];
        foreach ($registers as $register) {
            if ($register instanceof MeterRegister && $register->getMeter()->getOwnerId() === $this->ownerId()) {
                $lookup[$register->getId()] = $register;
            }
        }

        $position = 0;

        foreach ($positiveIds as $registerId) {
            if (isset($lookup[$registerId])) {
                $meter->addComponent(new CalculatedMeterComponent($meter, $lookup[$registerId], null, '1.000000', $position++));
            }
        }

        foreach ($negativeIds as $registerId) {
            if (isset($lookup[$registerId])) {
                $meter->addComponent(new CalculatedMeterComponent($meter, $lookup[$registerId], null, '-1.000000', $position++));
            }
        }
    }

    /**
     * @return list<int>
     */
    private function selectedIdsFromComponents(CalculatedMeter $meter, int $sign): array
    {
        $ids = [];

        foreach ($meter->getComponents() as $component) {
            if (!$component instanceof CalculatedMeterComponent || !$component->hasSourceRegister()) {
                continue;
            }

            $coefficient = $component->getCoefficient();
            if (($sign > 0 && $coefficient === '1.000000') || ($sign < 0 && $coefficient === '-1.000000')) {
                $register = $component->getSourceRegister();
                if ($register instanceof MeterRegister && $register->getId() !== null) {
                    $ids[] = $register->getId();
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private function denyUnlessValidCsrf(string $id, string $token): void
    {
        if (!$this->isCsrfTokenValid($id, $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    /**
     * @param array{
     *     name?: string,
     *     unit?: string,
     *     scale?: int,
     *     isActive?: bool,
     *     isHiddenInConsumption?: bool,
     *     selected_positive_ids?: list<int>,
     *     selected_negative_ids?: list<int>
     * } $values
     * @param array{
     *     positiveSourceIds?: list<string>,
     *     negativeSourceIds?: list<string>
     * } $errors
     */
    private function renderForm(EntityManagerInterface $entityManager, ?CalculatedMeter $calculatedMeter = null, array $values = [], array $errors = []): Response
    {
        $isEdit = $calculatedMeter instanceof CalculatedMeter;

        return $this->render('calculated_meter/form.html.twig', [
            'calculated_meter' => $calculatedMeter,
            'meter_units' => MeterUnit::cases(),
            'meter_groups' => $this->utilityTypeGrouping->groupMetersForSelection($this->ownedMeters($entityManager)),
            'selected_positive_ids' => $values['selected_positive_ids'] ?? ($isEdit ? $this->selectedIdsFromComponents($calculatedMeter, 1) : []),
            'selected_negative_ids' => $values['selected_negative_ids'] ?? ($isEdit ? $this->selectedIdsFromComponents($calculatedMeter, -1) : []),
            'form_name' => $values['name'] ?? ($calculatedMeter?->getName() ?? ''),
            'form_unit' => $values['unit'] ?? ($calculatedMeter?->getUnit()->value ?? MeterUnit::CubicMeter->value),
            'form_scale' => $values['scale'] ?? ($calculatedMeter?->getScale() ?? 3),
            'form_is_active' => $values['isActive'] ?? ($calculatedMeter?->isActive() ?? true),
            'form_is_hidden_in_consumption' => $values['isHiddenInConsumption'] ?? ($calculatedMeter?->isHiddenInConsumption() ?? false),
            'form_errors' => $errors,
        ]);
    }
}
