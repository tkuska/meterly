<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ConsumptionRepository;
use App\Service\ConsumptionCalculator;
use App\Service\UtilityTypeGrouping;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

#[Route('/consumption')]
final class ConsumptionController extends AbstractController
{
    #[Route('', name: 'app_consumption_index', methods: ['GET'])]
    public function index(
        Request $request,
        ConsumptionRepository $repository,
        UtilityTypeGrouping $grouping,
        ConsumptionCalculator $calculator,
    ): Response {
        $owner = $this->ownerId();
        $types = $repository->utilityTypes($owner);
        $requested = $request->query->get('type');
        $selected = $types[0] ?? null;
        $labels = [];
        foreach ($types as $type) {
            $labels[$type->value] = $grouping->label($type);
            if ($type->value === $requested) {
                $selected = $type;
            }
        }

        $meters = $selected ? $repository->meters($owner, $selected) : [];
        $calculatedMeters = $selected ? $grouping->calculatedMetersFor($meters, $repository->calculatedMeters($owner)) : [];

        return $this->render('consumption/index.html.twig', [
            'utilities' => $labels,
            'selected' => $selected?->value,
            'report' => $calculator->buildReport($meters, $calculatedMeters),
        ]);
    }

    private function ownerId(): string
    {
        $user = $this->getUser();

        if (!$user instanceof UserInterface) {
            throw $this->createAccessDeniedException();
        }

        return $user->getUserIdentifier();
    }
}
