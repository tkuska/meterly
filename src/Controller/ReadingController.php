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
use App\Repository\MeterReadingRepository;
use App\Service\DecimalArithmetic;
use App\Service\DuplicateReadingInSessionException;
use App\Service\MeterPhotoStorage;
use App\Service\ReadingChecklist;
use App\Service\ReadingConfirmation;
use App\Service\ReadingPhotoWorkflow;
use App\Service\ReadingSessionManager;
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
        private readonly ReadingChecklist $checklist,
        private readonly ReadingConfirmation $confirmation,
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

        if (!$register instanceof MeterRegister || !$register->isActive() || $register->getMeter()->getOwnerId() !== $this->ownerId()) {
            throw $this->createNotFoundException();
        }

        $model = new ReadingEditFormModel();
        $model->measuredAt = new \DateTimeImmutable();
        $form = $this->createReadingValueForm($register, $model);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->renderIndex($entityManager, $readingSessionManager, readingFormViews: [
                $register->getId() => $form->createView(),
            ]);
        }

        $reading = new MeterReading($register, null, null, $model->measuredAt);
        try {
            $this->confirmation->confirm($reading, $model->confirmedValue, $this->ownerId());
            $readingSessionManager->attachReadingToSession($reading, $this->ownerId());
        } catch (\DomainException $exception) {
            $form->get('confirmedValue')->addError(new FormError($exception->getMessage()));

            return $this->renderIndex($entityManager, $readingSessionManager, readingFormViews: [
                $register->getId() => $form->createView(),
            ]);
        }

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

        if (!$register instanceof MeterRegister || !$register->isActive() || $register->getMeter()->getOwnerId() !== $this->ownerId()) {
            throw $this->createNotFoundException();
        }

        $model = new ReadingPhotoFormModel();
        $form = $this->createReadingPhotoForm($register, $model);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid() || !$model->photo instanceof UploadedFile) {
            return $this->renderIndex(
                $entityManager,
                $readingSessionManager,
                [$register->getId() => $form->createView()],
            );
        }

        $measuredAt = new \DateTimeImmutable();
        try {
            $result = $readingPhotoWorkflow->createReadingFromPhoto(
                $register, $model->photo, $measuredAt, $this->ownerId(), $model->crop(),
            );
        } catch (\InvalidArgumentException|DuplicateReadingInSessionException $exception) {
            $form->get('photo')->addError(new FormError($exception->getMessage()));

            return $this->renderIndex(
                $entityManager,
                $readingSessionManager,
                [$register->getId() => $form->createView()],
            );
        }

        foreach ($result['warnings'] as $warning) {
            $this->addFlash('warning', $warning);
        }

        return $this->redirectToRoute('app_reading_edit', ['id' => $result['reading']->getId()]);
    }

    private function renderIndex(
        EntityManagerInterface $entityManager,
        ReadingSessionManager $readingSessionManager,
        array $photoFormViews = [],
        array $readingFormViews = [],
    ): Response {
        $meters = $entityManager->getRepository(Meter::class)->createQueryBuilder('m')
            ->addSelect('r', 'reading')
            ->leftJoin('m.registers', 'r')
            ->leftJoin('r.readings', 'reading')
            ->where('m.ownerId = :owner')->setParameter('owner', $this->ownerId())
            ->orderBy('m.name', 'ASC')->addOrderBy('m.id', 'ASC')
            ->getQuery()->getResult();
        $sessions = $entityManager->getRepository(ReadingSession::class)->createQueryBuilder('s')
            ->addSelect('reading')->leftJoin('s.readings', 'reading')
            ->where('s.ownerId = :owner')->setParameter('owner', $this->ownerId())
            ->orderBy('s.id', 'DESC')
            ->getQuery()->getResult();
        $session = $readingSessionManager->getOpenSession($this->ownerId());
        $sections = $this->checklist->build($meters, $session);

        foreach ($meters as $meter) {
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
            'sections' => $sections,
            'total' => count($sections['todo']) + count($sections['review']) + count($sections['confirmed']),
            'open_session' => $session,
            'session_groups' => $this->utilityTypeGrouping->groupSessions($sessions),
            'reading_forms' => $readingFormViews,
            'photo_forms' => $photoFormViews,
        ]);
    }

    #[Route('/{id}/photo', name: 'app_reading_photo', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function photo(MeterReading $reading, Request $request, MeterPhotoStorage $storage): Response
    {
        $this->denyAccessUnlessGranted('ROLE_READING_MANAGER');
        $this->denyUnlessOwnedReading($reading);
        $photo = $reading->getPhoto();
        if ($request->query->getBoolean('original')) {
            if (!$reading->canEditPhoto()) {
                throw $this->createNotFoundException();
            }
            $photo = $photo->getOriginalPhoto() ?? $photo;
        }
        if (null === $photo || $photo->getOwnerId() !== $this->ownerId() || !is_file($storage->absolutePath($photo))) {
            throw $this->createNotFoundException();
        }

        $filename = $photo->getMimeType() === 'image/png' ? 'licznik.png' : 'licznik.jpg';
        $response = $this->file($storage->absolutePath($photo), $filename, 'inline');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route('/{id}/replace-photo', name: 'app_reading_replace_photo', requirements: ['id' => '\d+'], defaults: ['editExisting' => false], methods: ['POST'])]
    #[Route('/{id}/edit-photo', name: 'app_reading_edit_photo', requirements: ['id' => '\d+'], defaults: ['editExisting' => true], methods: ['POST'])]
    public function changePhoto(MeterReading $reading, bool $editExisting, Request $request, ReadingPhotoWorkflow $workflow): Response
    {
        $this->denyAccessUnlessGranted('ROLE_READING_MANAGER');
        $this->denyUnlessOwnedReading($reading);
        if (!($editExisting ? $reading->canEditPhoto() : $reading->canReplacePhoto())) {
            throw $this->createNotFoundException();
        }

        $form = $this->photoChangeForm($reading, $editExisting);
        $form->handleRequest($request);
        $model = $form->getData();
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $warnings = $editExisting
                    ? $workflow->editPhoto($reading, $this->ownerId(), $model->crop())
                    : $workflow->replacePhoto($reading, $model->photo, $this->ownerId(), $model->crop());
                foreach ($warnings as $warning) {
                    $this->addFlash('warning', $warning);
                }
                if ($editExisting) {
                    $this->addFlash('success', 'Zdjęcie zostało zapisane.');
                }
            } catch (\InvalidArgumentException|\DomainException $exception) {
                $this->addFlash('warning', $exception->getMessage());
            }
        } else {
            $this->addFlash('warning', $editExisting
                ? 'Nie zapisano zmian. Sprawdź aktualne zdjęcie i zaznacz kadr ponownie.'
                : 'Nie zmieniono zdjęcia. Sprawdź plik i spróbuj ponownie.');
        }

        return $this->redirectToRoute('app_reading_edit', ['id' => $reading->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/edit', name: 'app_reading_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(MeterReading $reading, Request $request, EntityManagerInterface $entityManager, MeterReadingRepository $readings): Response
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
            'csrf_token_id' => 'edit_reading_'.$reading->getId().'_'.$reading->getPhoto()?->getId(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $isConfirmation = null === $reading->getConfirmedValue();
            try {
                $this->confirmation->confirm($reading, $model->confirmedValue, $this->ownerId(), $model->measurementTimeFor($reading));
                $entityManager->flush();
                $this->addFlash('success', $isConfirmation ? 'Odczyt potwierdzony.' : 'Odczyt został poprawiony.');

                return $this->redirectToRoute('app_reading_index');
            } catch (\DomainException $exception) {
                $form->get('confirmedValue')->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('reading/edit.html.twig', [
            'reading' => $reading,
            'suggestion' => $readings->photoSuggestion($reading),
            'photo_edit_form' => $reading->canEditPhoto() ? $this->photoChangeForm($reading, true)->createView() : null,
            'replacement_form' => $reading->canReplacePhoto() ? $this->photoChangeForm($reading, false)->createView() : null,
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

        if (!$session instanceof ReadingSession) {
            $this->addFlash('info', 'Brak aktywnych rejestrów do otwarcia sesji.');
        }

        return $this->redirectToRoute('app_reading_index');
    }

    #[Route('/sessions/close', name: 'app_reading_session_close', methods: ['POST'])]
    public function closeSession(Request $request, EntityManagerInterface $entityManager, ReadingSessionManager $readingSessionManager): RedirectResponse
    {
        $this->denyAccessUnlessGranted('ROLE_READING_MANAGER');

        $session = $readingSessionManager->getOpenSession($this->ownerId());
        if ($session === null) {
            $this->addFlash('info', 'Nie ma aktywnej sesji do zamknięcia.');

            return $this->redirectToRoute('app_reading_index');
        }

        $this->denyUnlessValidCsrf('close_reading_session_'.$session->getId(), (string) $request->request->get('_token'));
        $closedSession = $readingSessionManager->closeOpenSession($session);
        $entityManager->flush();

        if ($closedSession === null) {
            $this->addFlash('info', 'Pusta sesja została usunięta.');
        } elseif ($closedSession->isIncomplete()) {
            $this->addFlash('warning', 'Sesja została zamknięta jako niekompletna.');
        } else {
            $this->addFlash('success', 'Sesja została zamknięta.');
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

    private function photoChangeForm(MeterReading $reading, bool $editExisting): FormInterface
    {
        $action = $editExisting ? 'edit_photo' : 'replace_photo';
        $photo = $reading->getPhoto();
        $model = $editExisting ? ReadingPhotoFormModel::forEdit($photo) : new ReadingPhotoFormModel();

        return $this->createForm(ReadingPhotoFormType::class, $model, [
            'edit_existing' => $editExisting,
            'action' => $this->generateUrl('app_reading_'.$action, ['id' => $reading->getId()]),
            'csrf_token_id' => $action.'_'.$reading->getId().'_'.$photo->getId().'_'.$reading->getStatus()->value,
        ]);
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

    private function denyUnlessValidCsrf(string $id, string $token): void
    {
        if (!$this->isCsrfTokenValid($id, $token)) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }
}
