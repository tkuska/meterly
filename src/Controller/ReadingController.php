<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\ReadingSession;
use App\Form\Model\ReadingEditFormModel;
use App\Form\Model\ReadingPhotoFormModel;
use App\Form\ReadingEditFormType;
use App\Form\ReadingPhotoFormType;
use App\Service\DecimalArithmetic;
use App\Service\DuplicateReadingInSessionException;
use App\Service\ReadingPhotoWorkflow;
use App\Service\ReadingSessionManager;
use App\Service\Recognition\RecognitionCrop;
use App\Service\UtilityTypeGrouping;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

#[Route('/readings')]
final class ReadingController extends AbstractController
{
    public function __construct(
        private readonly DecimalArithmetic $decimalArithmetic,
        private readonly UtilityTypeGrouping $utilityTypeGrouping,
    ) {
    }

    #[Route('', name: 'app_reading_index', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager, ReadingSessionManager $readingSessionManager): Response
    {
        $this->denyAccessUnlessGranted('ROLE_READING_MANAGER');

        return $this->renderIndex($entityManager, $readingSessionManager);
    }

    #[Route('/registers/{registerId}/new', name: 'app_reading_new', requirements: ['registerId' => '\d+'], methods: ['POST'])]
    public function add(int $registerId, Request $request, EntityManagerInterface $entityManager, ReadingSessionManager $readingSessionManager): Response
    {
        $this->denyAccessUnlessGranted('ROLE_READING_MANAGER');

        $register = $entityManager->getRepository(MeterRegister::class)->find($registerId);

        if (!$register instanceof MeterRegister || $register->getMeter()->getOwnerId() !== $this->ownerId()) {
            throw $this->createNotFoundException();
        }

        $model = new ReadingEditFormModel();
        $model->measuredAt = new \DateTimeImmutable();
        $form = $this->createReadingValueForm($register, $model);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderIndex($entityManager, $readingSessionManager, [], [], [], [], [], [
                $register->getId() => $form->createView(),
            ]);
        }

        $measuredAt = $model->measuredAt ?? new \DateTimeImmutable();
        $confirmedValue = $this->decimalArithmetic->normalize($model->confirmedValue, $register->getScale());
        $previousReading = $this->previousConfirmedReading($register, $measuredAt);

        if ($previousReading instanceof MeterReading && $this->decimalArithmetic->compare($confirmedValue, $previousReading->getConfirmedValue() ?? '0.000000', $register->getScale()) < 0) {
            $form->get('confirmedValue')->addError(new FormError('Stan licznika nie może być mniejszy niż poprzedni odczyt.'));

            return $this->renderIndex($entityManager, $readingSessionManager, [], [], [], [], [], [
                $register->getId() => $form->createView(),
            ]);
        }

        $reading = new MeterReading($register, null, null, $measuredAt);
        $reading->confirm($confirmedValue, $this->ownerId());
        try {
            $readingSessionManager->attachReadingToSession($reading, $this->ownerId());
        } catch (DuplicateReadingInSessionException $exception) {
            $form->get('confirmedValue')->addError(new FormError($exception->getMessage()));

            return $this->renderIndex($entityManager, $readingSessionManager, [], [], [], [], [], [
                $register->getId() => $form->createView(),
            ]);
        }

        $entityManager->persist($reading);
        $entityManager->flush();

        $this->addFlash('success', 'Odczyt został dodany.');

        return $this->redirectToRoute('app_reading_index');
    }

    #[Route('/registers/{registerId}/photo', name: 'app_reading_photo_new', requirements: ['registerId' => '\d+'], methods: ['POST'])]
    public function addFromPhoto(
        int $registerId,
        Request $request,
        EntityManagerInterface $entityManager,
        ReadingSessionManager $readingSessionManager,
        ReadingPhotoWorkflow $readingPhotoWorkflow,
    ): Response {
        $this->denyAccessUnlessGranted('ROLE_READING_MANAGER');

        $register = $entityManager->getRepository(MeterRegister::class)->find($registerId);

        if (!$register instanceof MeterRegister || $register->getMeter()->getOwnerId() !== $this->ownerId()) {
            throw $this->createNotFoundException();
        }

        $model = new ReadingPhotoFormModel();
        $form = $this->createReadingPhotoForm($register, $model);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid() || !$model->photo instanceof UploadedFile) {
            return $this->renderIndex(
                $entityManager,
                $readingSessionManager,
                [],
                [],
                [],
                [],
                [$register->getId() => $form->createView()],
            );
        }

        $measuredAt = new \DateTimeImmutable();
        $recognitionCrop = $this->recognitionCropFromPhotoModel($model);

        try {
            $result = $readingPhotoWorkflow->createReadingFromPhoto($register, $model->photo, $measuredAt, $this->ownerId(), $recognitionCrop);
        } catch (\InvalidArgumentException $exception) {
            $form->get('photo')->addError(new FormError($exception->getMessage()));

            return $this->renderIndex(
                $entityManager,
                $readingSessionManager,
                [],
                [],
                [],
                [],
                [$register->getId() => $form->createView()],
            );
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== 'Brak aktywnej sesji odczytów.') {
                throw $exception;
            }

            $form->get('photo')->addError(new FormError('Brak aktywnej sesji odczytów.'));

            return $this->renderIndex(
                $entityManager,
                $readingSessionManager,
                [],
                [],
                [],
                [],
                [$register->getId() => $form->createView()],
            );
        } catch (DuplicateReadingInSessionException $exception) {
            $form->get('photo')->addError(new FormError($exception->getMessage()));

            return $this->renderIndex(
                $entityManager,
                $readingSessionManager,
                [],
                [],
                [],
                [],
                [$register->getId() => $form->createView()],
            );
        }

        foreach ($result['warnings'] as $warning) {
            $this->addFlash('warning', $warning);
        }

        $this->addFlash('success', 'Zdjęcie zostało zapisane i przygotowane do weryfikacji.');

        return $this->redirectToRoute('app_reading_edit', ['id' => $result['reading']->getId()]);
    }

    /**
     * @param array<int, array{confirmedValue?: string, measuredAt?: string}> $formValues
     * @param array<int, array{confirmedValue?: list<string>}>                 $formErrors
     */
    private function renderIndex(EntityManagerInterface $entityManager, ReadingSessionManager $readingSessionManager, array $formValues = [], array $formErrors = [], array $photoFormValues = [], array $photoFormErrors = [], array $photoFormViews = [], array $readingFormViews = []): Response
    {
        $meters = $entityManager->getRepository(Meter::class)->findBy(
            ['ownerId' => $this->ownerId()],
            ['name' => 'ASC', 'id' => 'ASC'],
        );
        $sessions = $entityManager->getRepository(ReadingSession::class)->findBy(
            ['ownerId' => $this->ownerId()],
            ['id' => 'DESC'],
        );
        $hasRegisters = false;

        foreach ($meters as $meter) {
            if (!$meter->getRegisters()->isEmpty()) {
                $hasRegisters = true;
            }

            foreach ($meter->getRegisters() as $register) {
                if ($register instanceof MeterRegister && !isset($photoFormViews[$register->getId()])) {
                    $photoFormViews[$register->getId()] = $this->createReadingPhotoForm($register)->createView();
                }

                if ($register instanceof MeterRegister && !isset($readingFormViews[$register->getId()])) {
                    $model = new ReadingEditFormModel();
                    $model->measuredAt = new \DateTimeImmutable();
                    $readingFormViews[$register->getId()] = $this->createReadingValueForm($register, $model)->createView();
                }
            }
        }

        return $this->render('reading/index.html.twig', [
            'meter_groups' => $this->utilityTypeGrouping->groupMeters($meters),
            'has_registers' => $hasRegisters,
            'open_session' => $readingSessionManager->getOpenSession($this->ownerId()),
            'session_groups' => $this->utilityTypeGrouping->groupSessions($sessions),
            'reading_forms' => $readingFormViews,
            'photo_forms' => $photoFormViews,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_reading_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(MeterReading $reading, Request $request, EntityManagerInterface $entityManager, ReadingSessionManager $readingSessionManager): Response
    {
        $this->denyAccessUnlessGranted('ROLE_READING_MANAGER');
        $this->denyUnlessOwnedReading($reading);

        $session = $reading->getSession();
        if (!$session instanceof ReadingSession || !$session->isOpen()) {
            $this->addFlash('warning', 'Edycja wpisów jest możliwa tylko w otwartej sesji. Otwórz sesję ponownie, aby kontynuować.');

            return $this->redirectToRoute('app_reading_index');
        }

        $model = ReadingEditFormModel::fromReading($reading, $this->decimalArithmetic);
        $form = $this->createForm(ReadingEditFormType::class, $model, [
            'action' => $this->generateUrl('app_reading_edit', ['id' => $reading->getId()]),
            'csrf_token_id' => 'edit_reading_'.$reading->getId(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $confirmedValue = $this->decimalArithmetic->normalize($model->confirmedValue, $reading->getRegister()->getScale());
            $measuredAt = $model->measuredAt ?? new \DateTimeImmutable();
            $previousReading = $this->previousConfirmedReading($reading->getRegister(), $measuredAt, $reading->getId());

            if ($previousReading instanceof MeterReading && $this->decimalArithmetic->compare($confirmedValue, $previousReading->getConfirmedValue() ?? '0.000000', $reading->getRegister()->getScale()) < 0) {
                $form->get('confirmedValue')->addError(new FormError('Stan licznika nie może być mniejszy niż poprzedni odczyt.'));
            } else {
                $reading->updateConfirmedReading(
                    $confirmedValue,
                    $measuredAt,
                    $this->ownerId(),
                );
                $entityManager->flush();
                if ($readingSessionManager->closeOpenSessionIfComplete($this->ownerId()) instanceof ReadingSession) {
                    $entityManager->flush();
                }

                $this->addFlash('success', 'Odczyt został poprawiony.');

                return $this->redirectToRoute('app_reading_index');
            }
        }

        return $this->render('reading/edit.html.twig', [
            'reading' => $reading,
            'form' => $form->createView(),
        ]);
    }

    #[Route('/{id}/delete', name: 'app_reading_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(MeterReading $reading, Request $request, EntityManagerInterface $entityManager, ReadingSessionManager $readingSessionManager): RedirectResponse
    {
        $this->denyAccessUnlessGranted('ROLE_READING_MANAGER');
        $this->denyUnlessOwnedReading($reading);

        $session = $reading->getSession();
        if (!$session instanceof ReadingSession || !$session->isOpen()) {
            $this->addFlash('warning', 'Usuwanie wpisów jest możliwe tylko w otwartej sesji. Otwórz sesję ponownie, aby kontynuować.');

            return $this->redirectToRoute('app_reading_index');
        }

        $this->denyUnlessValidCsrf('delete_reading_'.$reading->getId(), (string) $request->request->get('_token'));

        $session->removeReading($reading);
        $entityManager->remove($reading);
        $entityManager->flush();
        $readingSessionManager->reconcileAfterReadingDeletion($session);
        $entityManager->flush();

        $this->addFlash('success', 'Odczyt został usunięty.');

        return $this->redirectToRoute('app_reading_index');
    }

    #[Route('/sessions/open', name: 'app_reading_session_open', methods: ['POST'])]
    public function openSession(Request $request, EntityManagerInterface $entityManager, ReadingSessionManager $readingSessionManager): RedirectResponse
    {
        $this->denyAccessUnlessGranted('ROLE_READING_MANAGER');
        $this->denyUnlessValidCsrf('open_reading_session', (string) $request->request->get('_token'));

        $session = $readingSessionManager->ensureOpenSession($this->ownerId());
        $entityManager->flush();

        if ($session instanceof ReadingSession) {
            $this->addFlash('success', 'Sesja została otwarta.');
        } else {
            $this->addFlash('info', 'Brak aktywnych rejestrów do otwarcia sesji.');
        }

        return $this->redirectToRoute('app_reading_index');
    }

    #[Route('/sessions/close', name: 'app_reading_session_close', methods: ['POST'])]
    public function closeSession(Request $request, EntityManagerInterface $entityManager, ReadingSessionManager $readingSessionManager): RedirectResponse
    {
        $this->denyAccessUnlessGranted('ROLE_READING_MANAGER');
        $this->denyUnlessValidCsrf('close_reading_session', (string) $request->request->get('_token'));

        $session = $readingSessionManager->getOpenSession($this->ownerId());
        $hadReadings = $session instanceof ReadingSession ? $session->getReadings()->count() : 0;

        $closedSession = $readingSessionManager->closeOpenSession($this->ownerId());
        $entityManager->flush();

        if ($closedSession instanceof ReadingSession) {
            $message = $closedSession->isIncomplete()
                ? 'Sesja została zamknięta jako niekompletna.'
                : 'Sesja została zamknięta.';
            $this->addFlash($closedSession->isIncomplete() ? 'warning' : 'success', $message);
        } elseif ($session instanceof ReadingSession && $hadReadings === 0) {
            $this->addFlash('info', 'Pusta sesja została usunięta.');
        } else {
            $this->addFlash('info', 'Nie ma aktywnej sesji do zamknięcia.');
        }

        return $this->redirectToRoute('app_reading_index');
    }

    #[Route('/sessions/{id}/reopen', name: 'app_reading_session_reopen', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function reopenSession(ReadingSession $session, Request $request, EntityManagerInterface $entityManager, ReadingSessionManager $readingSessionManager): RedirectResponse
    {
        $this->denyAccessUnlessGranted('ROLE_READING_MANAGER');

        if ($session->getOwnerId() !== $this->ownerId()) {
            throw $this->createNotFoundException();
        }

        $this->denyUnlessValidCsrf('reopen_reading_session_'.$session->getId(), (string) $request->request->get('_token'));

        $readingSessionManager->reopenSession($session);
        $entityManager->flush();

        $this->addFlash('success', 'Sesja została ponownie otwarta.');

        return $this->redirectToRoute('app_reading_index');
    }

    private function ownerId(): string
    {
        $user = $this->getUser();

        if (!$user instanceof UserInterface) {
            throw $this->createAccessDeniedException();
        }

        return $user->getUserIdentifier();
    }

    private function denyUnlessOwnedReading(MeterReading $reading): void
    {
        if ($reading->getRegister()->getMeter()->getOwnerId() !== $this->ownerId()) {
            throw $this->createNotFoundException();
        }
    }

    private function previousConfirmedReading(MeterRegister $register, \DateTimeImmutable $measuredAt, ?int $ignoreReadingId = null): ?MeterReading
    {
        $readings = array_filter(
            $register->getReadings()->toArray(),
            static function (MeterReading $reading) use ($measuredAt, $ignoreReadingId): bool {
                if ($reading->getStatus() !== \App\Enum\MeterReadingStatus::Confirmed) {
                    return false;
                }

                if ($ignoreReadingId !== null && $reading->getId() === $ignoreReadingId) {
                    return false;
                }

                if ($reading->getMeasuredAt() < $measuredAt) {
                    return true;
                }

                return $reading->getMeasuredAt() == $measuredAt && $ignoreReadingId !== null && ($reading->getId() ?? 0) < $ignoreReadingId;
            },
        );

        if ($readings === []) {
            return null;
        }

        usort($readings, static function (MeterReading $left, MeterReading $right): int {
            $dateCompare = $right->getMeasuredAt() <=> $left->getMeasuredAt();

            if ($dateCompare !== 0) {
                return $dateCompare;
            }

            return ($right->getId() ?? 0) <=> ($left->getId() ?? 0);
        });

        return $readings[0] ?? null;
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

    private function decimalString(Request $request, string $name, int $scale): string
    {
        $value = str_replace(',', '.', $this->requiredString($request, $name));

        if (!preg_match('/^\d+(\.\d{1,6})?$/', $value)) {
            throw new BadRequestHttpException('Invalid decimal value.');
        }

        return $this->decimalArithmetic->normalize($value, $scale);
    }

    private function measuredAt(Request $request): \DateTimeImmutable
    {
        $value = $this->nullableString($request, 'measuredAt');

        if ($value === null) {
            return new \DateTimeImmutable();
        }

        $date = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $value);

        if (!$date instanceof \DateTimeImmutable) {
            throw new BadRequestHttpException('Invalid measurement date.');
        }

        return $date;
    }

    private function createReadingPhotoForm(MeterRegister $register, ?ReadingPhotoFormModel $model = null): FormInterface
    {
        return $this->createForm(ReadingPhotoFormType::class, $model ?? new ReadingPhotoFormModel(), [
            'action' => $this->generateUrl('app_reading_photo_new', ['registerId' => $register->getId()]),
            'csrf_token_id' => 'reading_photo_'.$register->getId(),
        ]);
    }

    private function createReadingValueForm(MeterRegister $register, ReadingEditFormModel $model): FormInterface
    {
        return $this->createForm(ReadingEditFormType::class, $model, [
            'action' => $this->generateUrl('app_reading_new', ['registerId' => $register->getId()]),
            'csrf_token_id' => 'reading_form_'.$register->getId(),
        ]);
    }

    private function recognitionCropFromPhotoModel(ReadingPhotoFormModel $model): ?RecognitionCrop
    {
        $left = (int) $model->cropLeft;
        $top = (int) $model->cropTop;
        $width = (int) $model->cropWidth;
        $height = (int) $model->cropHeight;

        if ($left === 0 && $top === 0 && $width === 10000 && $height === 10000) {
            return null;
        }

        return new RecognitionCrop($left, $top, $width, $height);
    }

    private function denyUnlessValidCsrf(string $id, string $token): void
    {
        if (!$this->isCsrfTokenValid($id, $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }
}
