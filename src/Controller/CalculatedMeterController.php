<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CalculatedMeter;
use App\Entity\CalculatedMeterComponent;
use App\Entity\Meter;
use App\Entity\MeterRegister;
use App\Form\CalculatedMeterFormType;
use App\Form\Model\CalculatedMeterFormModel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

#[Route('/virtual-meters')]
final class CalculatedMeterController extends AbstractController
{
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
        $model = new CalculatedMeterFormModel();
        $form = $this->createCalculatedMeterForm($entityManager, $model, false);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $meter = new CalculatedMeter($this->ownerId(), $model->name, $model->unit, $model->scale, $model->isHiddenInConsumption);
            $this->addSignedComponents($meter, $model->positiveSourceIds, $model->negativeSourceIds);
            $entityManager->persist($meter);
            $entityManager->flush();

            $this->addFlash('success', 'Licznik wirtualny został dodany.');

            return $this->redirectToRoute('app_calculated_meter_index');
        }

        return $this->renderCalculatedMeterForm($form->createView(), null);
    }

    #[Route('/{id}/edit', name: 'app_calculated_meter_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(CalculatedMeter $calculatedMeter, Request $request, EntityManagerInterface $entityManager): Response
    {
        $this->denyUnlessOwnedCalculatedMeter($calculatedMeter);

        $model = CalculatedMeterFormModel::fromCalculatedMeter($calculatedMeter);
        $form = $this->createCalculatedMeterForm($entityManager, $model, true, $calculatedMeter);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $calculatedMeter->updateDetails($model->name, $model->unit, $model->scale, $model->isActive, $model->isHiddenInConsumption);
            $calculatedMeter->clearComponents();
            $this->addSignedComponents($calculatedMeter, $model->positiveSourceIds, $model->negativeSourceIds);
            $entityManager->flush();

            $this->addFlash('success', 'Licznik wirtualny został zapisany.');

            return $this->redirectToRoute('app_calculated_meter_index');
        }

        return $this->renderCalculatedMeterForm($form->createView(), $calculatedMeter);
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

    /**
     * @return list<MeterRegister>
     */
    private function registerChoices(EntityManagerInterface $entityManager): array
    {
        $registers = [];

        foreach ($this->ownedMeters($entityManager) as $meter) {
            foreach ($meter->getRegisters() as $register) {
                if ($register instanceof MeterRegister) {
                    $registers[] = $register;
                }
            }
        }

        return $registers;
    }

    private function createCalculatedMeterForm(
        EntityManagerInterface $entityManager,
        CalculatedMeterFormModel $model,
        bool $includeActive,
        ?CalculatedMeter $calculatedMeter = null,
    ): FormInterface {
        $action = $calculatedMeter instanceof CalculatedMeter
            ? $this->generateUrl('app_calculated_meter_edit', ['id' => $calculatedMeter->getId()])
            : $this->generateUrl('app_calculated_meter_new');

        return $this->createForm(CalculatedMeterFormType::class, $model, [
            'action' => $action,
            'include_active' => $includeActive,
            'register_choices' => $this->registerChoices($entityManager),
            'csrf_token_id' => $calculatedMeter instanceof CalculatedMeter
                ? 'calculated_meter_form_'.$calculatedMeter->getId()
                : 'calculated_meter_form',
        ]);
    }

    private function renderCalculatedMeterForm(FormView $form, ?CalculatedMeter $calculatedMeter): Response
    {
        return $this->render('calculated_meter/form.html.twig', [
            'calculated_meter' => $calculatedMeter,
            'form' => $form,
        ]);
    }

    /**
     * @param list<MeterRegister> $positiveRegisters
     * @param list<MeterRegister> $negativeRegisters
     */
    private function addSignedComponents(CalculatedMeter $meter, array $positiveRegisters, array $negativeRegisters): void
    {
        $position = 0;

        foreach ($positiveRegisters as $register) {
            if ($register instanceof MeterRegister) {
                $meter->addComponent(new CalculatedMeterComponent($meter, $register, null, '1.000000', $position++));
            }
        }

        foreach ($negativeRegisters as $register) {
            if ($register instanceof MeterRegister) {
                $meter->addComponent(new CalculatedMeterComponent($meter, $register, null, '-1.000000', $position++));
            }
        }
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

    private function denyUnlessValidCsrf(string $id, string $token): void
    {
        if (!$this->isCsrfTokenValid($id, $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }
}
