<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Meter;
use App\Entity\MeterRegister;
use App\Enum\MeterRegisterKind;
use App\Enum\MeterUnit;
use App\Enum\UtilityType;
use App\Service\UtilityTypeGrouping;
use App\Service\ReadingSessionManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

#[Route('/meters')]
final class MeterController extends AbstractController
{
    public function __construct(
        private readonly ReadingSessionManager $readingSessionManager,
        private readonly UtilityTypeGrouping $utilityTypeGrouping,
    ) {
    }

    #[Route('', name: 'app_meter_index', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager): Response
    {
        $ownerId = $this->ownerId();
        $meters = $entityManager->getRepository(Meter::class)->findBy(
            ['ownerId' => $ownerId],
            ['name' => 'ASC', 'id' => 'ASC'],
        );
        return $this->render('meter/index.html.twig', [
            'meter_groups' => $this->utilityTypeGrouping->groupMeters($meters),
        ]);
    }

    #[Route('/new', name: 'app_meter_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        if ($request->isMethod('POST')) {
            $this->denyUnlessValidCsrf('meter_form', (string) $request->request->get('_token'));

            $utilityType = $this->utilityType($request);
            $meter = new Meter(
                $this->ownerId(),
                $this->requiredString($request, 'name'),
                $utilityType,
            );
            $meter->setSerialNumber($this->nullableString($request, 'serialNumber'));

            $register = new MeterRegister(
                $meter,
                'Główny',
                $this->meterUnit($request, $utilityType),
                3,
                MeterRegisterKind::General,
                $request->request->getBoolean('isHiddenInConsumption'),
            );
            $meter->addRegister($register);

            $entityManager->persist($meter);
            $entityManager->persist($register);
            $entityManager->flush();
            $this->readingSessionManager->syncOpenSession($this->ownerId());
            $entityManager->flush();

            $this->addFlash('success', 'Licznik został dodany.');

            return $this->redirectToRoute('app_meter_show', ['id' => $meter->getId()]);
        }

        return $this->render('meter/form.html.twig', [
            'meter' => null,
            'utility_types' => UtilityType::cases(),
            'meter_units' => MeterUnit::cases(),
            'default_meter_unit' => MeterUnit::CubicMeter,
        ]);
    }

    #[Route('/{id}', name: 'app_meter_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(Meter $meter): Response
    {
        $this->denyUnlessOwner($meter);

        return $this->render('meter/show.html.twig', [
            'meter' => $meter,
            'register_kinds' => MeterRegisterKind::cases(),
            'meter_units' => MeterUnit::cases(),
        ]);
    }

    #[Route('/{id}/edit', name: 'app_meter_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Meter $meter, Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->denyUnlessOwner($meter);

        if ($request->isMethod('POST')) {
            $this->denyUnlessValidCsrf('meter_form_'.$meter->getId(), (string) $request->request->get('_token'));

            $meter->updateDetails(
                $this->requiredString($request, 'name'),
                $this->utilityType($request),
                $this->nullableString($request, 'serialNumber'),
            );
            $entityManager->flush();

            $this->addFlash('success', 'Licznik został zapisany.');

            return $this->redirectToRoute('app_meter_show', ['id' => $meter->getId()]);
        }

        return $this->render('meter/form.html.twig', [
            'meter' => $meter,
            'utility_types' => UtilityType::cases(),
            'meter_units' => MeterUnit::cases(),
        ]);
    }

    #[Route('/{id}/delete', name: 'app_meter_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Meter $meter, Request $request, EntityManagerInterface $entityManager): RedirectResponse
    {
        $this->denyUnlessOwner($meter);
        $this->denyUnlessValidCsrf('delete_meter_'.$meter->getId(), (string) $request->request->get('_token'));

        $entityManager->remove($meter);
        $entityManager->flush();
        $this->readingSessionManager->syncOpenSession($this->ownerId());
        $entityManager->flush();

        $this->addFlash('success', 'Licznik został usunięty.');

        return $this->redirectToRoute('app_meter_index');
    }

    #[Route('/{id}/registers/new', name: 'app_meter_register_new', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function addRegister(Meter $meter, Request $request, EntityManagerInterface $entityManager): RedirectResponse
    {
        $this->denyUnlessOwner($meter);
        $this->denyUnlessValidCsrf('register_form_'.$meter->getId(), (string) $request->request->get('_token'));

        $register = new MeterRegister(
            $meter,
            $this->requiredString($request, 'name'),
            $this->meterUnitFromRequest($request),
            $this->intValue($request, 'scale'),
            $this->registerKind($request),
            $request->request->getBoolean('isHiddenInConsumption'),
        );
        $meter->addRegister($register);

        $entityManager->persist($register);
        $entityManager->flush();
        $this->readingSessionManager->syncOpenSession($this->ownerId());
        $entityManager->flush();

        $this->addFlash('success', 'Rejestr został dodany.');

        return $this->redirectToRoute('app_meter_show', ['id' => $meter->getId()]);
    }

    #[Route('/{meterId}/registers/{registerId}/edit', name: 'app_meter_register_edit', requirements: ['meterId' => '\d+', 'registerId' => '\d+'], methods: ['POST'])]
    public function editRegister(int $meterId, int $registerId, Request $request, EntityManagerInterface $entityManager): RedirectResponse
    {
        $meter = $this->ownedMeter($entityManager, $meterId);
        $register = $this->ownedRegister($entityManager, $meter, $registerId);
        $this->denyUnlessValidCsrf('edit_register_'.$register->getId(), (string) $request->request->get('_token'));

        $register->updateDetails(
            $this->requiredString($request, 'name'),
            $this->meterUnitFromRequest($request),
            $this->intValue($request, 'scale'),
            $this->registerKind($request),
            $request->request->getBoolean('isActive'),
            $request->request->getBoolean('isHiddenInConsumption'),
        );
        $entityManager->flush();

        $this->addFlash('success', 'Rejestr został zapisany.');

        return $this->redirectToRoute('app_meter_show', ['id' => $meter->getId()]);
    }

    #[Route('/{meterId}/registers/{registerId}/delete', name: 'app_meter_register_delete', requirements: ['meterId' => '\d+', 'registerId' => '\d+'], methods: ['POST'])]
    public function deleteRegister(int $meterId, int $registerId, Request $request, EntityManagerInterface $entityManager): RedirectResponse
    {
        $meter = $this->ownedMeter($entityManager, $meterId);
        $register = $this->ownedRegister($entityManager, $meter, $registerId);
        $this->denyUnlessValidCsrf('delete_register_'.$register->getId(), (string) $request->request->get('_token'));

        $entityManager->remove($register);
        $entityManager->flush();
        $this->readingSessionManager->syncOpenSession($this->ownerId());
        $entityManager->flush();

        $this->addFlash('success', 'Rejestr został usunięty.');

        return $this->redirectToRoute('app_meter_show', ['id' => $meter->getId()]);
    }

    private function ownerId(): string
    {
        $user = $this->getUser();

        if (!$user instanceof UserInterface) {
            throw $this->createAccessDeniedException();
        }

        return $user->getUserIdentifier();
    }

    private function denyUnlessOwner(Meter $meter): void
    {
        if ($meter->getOwnerId() !== $this->ownerId()) {
            throw $this->createAccessDeniedException();
        }
    }

    private function ownedMeter(EntityManagerInterface $entityManager, int $meterId): Meter
    {
        $meter = $entityManager->getRepository(Meter::class)->findOneBy([
            'id' => $meterId,
            'ownerId' => $this->ownerId(),
        ]);

        if (!$meter instanceof Meter) {
            throw $this->createNotFoundException();
        }

        return $meter;
    }

    private function ownedRegister(EntityManagerInterface $entityManager, Meter $meter, int $registerId): MeterRegister
    {
        $register = $entityManager->getRepository(MeterRegister::class)->findOneBy([
            'id' => $registerId,
            'meter' => $meter,
        ]);

        if (!$register instanceof MeterRegister) {
            throw $this->createNotFoundException();
        }

        return $register;
    }

    private function requiredString(Request $request, string $name): string
    {
        $value = trim((string) $request->request->get($name));

        if ($value === '') {
            throw new BadRequestHttpException('Missing required field.');
        }

        return $value;
    }

    private function nullableString(Request $request, string $name): ?string
    {
        $value = trim((string) $request->request->get($name));

        return $value === '' ? null : $value;
    }

    private function intValue(Request $request, string $name): int
    {
        return max(0, min(6, (int) $request->request->get($name, 3)));
    }

    private function utilityType(Request $request): UtilityType
    {
        return UtilityType::tryFrom((string) $request->request->get('utilityType')) ?? UtilityType::Water;
    }

    private function registerKind(Request $request): MeterRegisterKind
    {
        return MeterRegisterKind::tryFrom((string) $request->request->get('kind')) ?? MeterRegisterKind::General;
    }

    private function meterUnit(Request $request, UtilityType $utilityType): MeterUnit
    {
        $default = $this->defaultMeterUnit($utilityType);
        $unit = MeterUnit::tryFrom((string) $request->request->get('unit'));

        return $unit ?? $default;
    }

    private function meterUnitFromRequest(Request $request): MeterUnit
    {
        $unit = MeterUnit::tryFrom((string) $request->request->get('unit'));

        if (!$unit instanceof MeterUnit) {
            throw new BadRequestHttpException('Invalid meter unit.');
        }

        return $unit;
    }

    private function defaultMeterUnit(UtilityType $utilityType): MeterUnit
    {
        return match ($utilityType) {
            UtilityType::Electricity => MeterUnit::KilowattHour,
            UtilityType::Heat => MeterUnit::Gigajoule,
            default => MeterUnit::CubicMeter,
        };
    }

    private function denyUnlessValidCsrf(string $id, string $token): void
    {
        if (!$this->isCsrfTokenValid($id, $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }
}
