<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Meter;
use App\Entity\CalculatedMeter;
use App\Service\ConsumptionCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

#[Route('/consumption')]
final class ConsumptionController extends AbstractController
{
    #[Route('', name: 'app_consumption_index', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager, ConsumptionCalculator $calculator): Response
    {
        $meters = $entityManager->getRepository(Meter::class)->findBy(
            ['ownerId' => $this->ownerId()],
            ['name' => 'ASC', 'id' => 'ASC'],
        );
        $calculatedMeters = $entityManager->getRepository(CalculatedMeter::class)->findBy(
            ['ownerId' => $this->ownerId()],
            ['name' => 'ASC', 'id' => 'ASC'],
        );

        return $this->render('consumption/index.html.twig', [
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
