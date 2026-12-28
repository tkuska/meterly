<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Meter;
use App\Entity\MeterPhoto;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\ReadingSession;
use App\Entity\RecognitionAttempt;
use App\Enum\MeterRegisterKind;
use App\Enum\MeterUnit;
use App\Enum\ReadingSessionStatus;
use App\Enum\UtilityType;
use App\Service\MeterPhotoStorage;
use App\Service\ReadingPhotoWorkflow;
use App\Service\ReadingSessionManager;
use App\Service\Recognition\MeterReadingRecognizerInterface;
use App\Service\Recognition\RecognitionCandidateData;
use App\Service\Recognition\RecognitionResult;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ReadingControllerTest extends WebTestCase
{
    public function testReadingDeleteIsBlockedUntilSessionIsReopened(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter($ownerId, 'Main water', UtilityType::Water);
        $register = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $meter->addRegister($register);

        $session = new ReadingSession($ownerId, 'Sesja 2026-07-11', 1);
        $session->closeComplete(new \DateTimeImmutable('2026-07-11 09:00:00'), new \DateTimeImmutable('2026-07-11 10:00:00'));

        $reading = new MeterReading($register, $session, null, new \DateTimeImmutable('2026-07-11 10:00:00'));
        $reading->confirm('88.125000', $ownerId);
        $reading->assignSession($session);

        $entityManager->persist($meter);
        $entityManager->persist($session);
        $entityManager->persist($reading);
        $entityManager->flush();

        $readingId = $reading->getId();
        $sessionId = $session->getId();
        self::assertNotNull($readingId);
        self::assertNotNull($sessionId);

        $client->request('POST', sprintf('/readings/%d/delete', $readingId), [
            '_token' => 'blocked',
        ]);

        self::assertResponseRedirects('/readings');
        $entityManager->clear();
        self::assertNotNull($entityManager->find(MeterReading::class, $readingId));

        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        $reopenToken = $this->extractToken(
            $content,
            sprintf('/readings/sessions/%d/reopen', $sessionId),
        );

        $client->request('POST', sprintf('/readings/sessions/%d/reopen', $sessionId), [
            '_token' => $reopenToken,
        ]);

        self::assertResponseRedirects('/readings');
        $entityManager->clear();
        $reopenedSession = $entityManager->find(ReadingSession::class, $sessionId);
        self::assertInstanceOf(ReadingSession::class, $reopenedSession);
        self::assertSame(ReadingSessionStatus::Open, $reopenedSession->getStatus());

        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        $deleteToken = $this->extractToken(
            $content,
            sprintf('/readings/%d/delete', $readingId),
        );

        $client->request('POST', sprintf('/readings/%d/delete', $readingId), [
            '_token' => $deleteToken,
        ]);

        self::assertResponseRedirects('/readings');
        $entityManager->clear();
        self::assertNull($entityManager->find(MeterReading::class, $readingId));
        self::assertNull($entityManager->find(ReadingSession::class, $sessionId));
    }

    public function testReadingIsAssignedToSessionAndClosesWhenComplete(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter($ownerId, 'Main water', UtilityType::Water);
        $register = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $meter->addRegister($register);
        $entityManager->persist($meter);
        $entityManager->flush();

        $entityManager->clear();
        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        $addAction = sprintf('/readings/registers/%d/new', $register->getId());
        $matches = [];
        self::assertSame(
            1,
            preg_match(
                '~<form[^>]+action="'.preg_quote($addAction, '~').'"[^>]*>.*?<input[^>]+name="_token"[^>]+value="([^"]+)"~s',
                $content,
                $matches,
            ),
        );
        $token = $matches[1];

        $client->request('POST', $addAction, [
            '_token' => $token,
            'confirmedValue' => '12.500000',
            'measuredAt' => '2026-07-11T10:00',
        ]);

        self::assertResponseRedirects('/readings');

        $entityManager->clear();
        $reading = $entityManager->getRepository(MeterReading::class)->findOneBy(['confirmedValue' => '12.500000']);
        self::assertInstanceOf(MeterReading::class, $reading);
        self::assertSame('12.500000', $reading->getConfirmedValue());
        self::assertInstanceOf(ReadingSession::class, $reading->getSession());
        self::assertSame(ReadingSessionStatus::Closed, $reading->getSession()->getStatus());
        self::assertSame(1, $reading->getSession()->getExpectedReadingCount());
        self::assertSame(1, $reading->getSession()->getReadings()->count());

        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('12.500', $content);
        self::assertStringNotContainsString('12.500000', $content);
    }

    public function testReadingAddShowsFieldValidationAndKeepsSubmittedValue(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter($ownerId, 'Main water', UtilityType::Water);
        $register = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $meter->addRegister($register);
        $entityManager->persist($meter);

        $previousReading = new MeterReading($register, null, null, new \DateTimeImmutable('2026-07-11 09:00:00'));
        $previousReading->confirm('12.500000', $ownerId);
        $entityManager->persist($previousReading);
        $entityManager->flush();

        $entityManager->clear();
        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        $addAction = sprintf('/readings/registers/%d/new', $register->getId());
        $matches = [];
        self::assertSame(
            1,
            preg_match(
                '~<form[^>]+action="'.preg_quote($addAction, '~').'"[^>]*>.*?<input[^>]+name="_token"[^>]+value="([^"]+)"~s',
                $content,
                $matches,
            ),
        );
        $token = $matches[1];

        $client->request('POST', $addAction, [
            '_token' => $token,
            'confirmedValue' => '11.000000',
            'measuredAt' => '2026-07-11T10:00',
        ]);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Stan licznika nie może być mniejszy niż poprzedni odczyt.', $content);
        self::assertStringContainsString('is-invalid', $content);
        self::assertStringContainsString('value="11.000000"', $content);

        $entityManager->clear();
        self::assertSame(1, $entityManager->getRepository(MeterReading::class)->count([]));
    }

    public function testReadingAddShowsFieldValidationForInvalidDecimal(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter($ownerId, 'Main water', UtilityType::Water);
        $register = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $meter->addRegister($register);
        $entityManager->persist($meter);
        $entityManager->flush();

        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        $action = sprintf('/readings/registers/%d/new', $register->getId());
        $token = $this->extractToken($content, $action);

        $client->request('POST', $action, [
            '_token' => $token,
            'confirmedValue' => 'abc',
            'measuredAt' => '2026-07-11T10:00',
        ]);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Podaj poprawny stan licznika.', $content);
        self::assertStringContainsString('is-invalid', $content);
        self::assertStringContainsString('value="abc"', $content);

        $entityManager->clear();
        self::assertSame(0, $entityManager->getRepository(MeterReading::class)->count([]));
    }

    public function testReadingPageSortsMetersAlphabeticallyWithinMedium(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $mainMeter = new Meter($ownerId, 'Zeta main', UtilityType::Water);
        $childMeter = new Meter($ownerId, 'Alpha child', UtilityType::Water);
        $standaloneMeter = new Meter($ownerId, 'Beta standalone', UtilityType::Water);

        $mainRegister = new MeterRegister($mainMeter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $childRegister = new MeterRegister($childMeter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $standaloneRegister = new MeterRegister($standaloneMeter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $mainMeter->addRegister($mainRegister);
        $childMeter->addRegister($childRegister);
        $standaloneMeter->addRegister($standaloneRegister);

        $entityManager->persist($mainMeter);
        $entityManager->persist($childMeter);
        $entityManager->persist($standaloneMeter);
        $entityManager->flush();

        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();

        $childPosition = strpos($content, 'Alpha child');
        $standalonePosition = strpos($content, 'Beta standalone');
        $mainPosition = strpos($content, 'Zeta main');

        self::assertIsInt($mainPosition);
        self::assertIsInt($childPosition);
        self::assertIsInt($standalonePosition);
        self::assertLessThan($standalonePosition, $childPosition);
        self::assertLessThan($mainPosition, $standalonePosition);
    }

    public function testDuplicateReadingInOpenSessionShowsValidationError(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter($ownerId, 'Main water', UtilityType::Water);
        $registerA = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $registerB = new MeterRegister($meter, 'Secondary', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $meter->addRegister($registerA);
        $meter->addRegister($registerB);
        $entityManager->persist($meter);
        $entityManager->flush();

        $entityManager->clear();
        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        $action = sprintf('/readings/registers/%d/new', $registerA->getId());
        $matches = [];
        self::assertSame(
            1,
            preg_match(
                '~<form[^>]+action="'.preg_quote($action, '~').'"[^>]*>.*?<input[^>]+name="_token"[^>]+value="([^"]+)"~s',
                $content,
                $matches,
            ),
        );
        $token = $matches[1];

        $client->request('POST', $action, [
            '_token' => $token,
            'confirmedValue' => '10.000000',
            'measuredAt' => '2026-07-11T10:00',
        ]);
        self::assertResponseRedirects('/readings');

        $entityManager->clear();
        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('action="'.$action.'"', $content);
        // Replay the original form, as from a stale browser tab.
        $client->request('POST', $action, [
            '_token' => $token,
            'confirmedValue' => '11.000000',
            'measuredAt' => '2026-07-11T11:00',
        ]);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Dla tego rejestru w tej sesji istnieje już odczyt.', $content);
        self::assertStringContainsString('value="11.000000"', $content);
        self::assertStringContainsString('2026-07-11T11:00', $content);
    }

    public function testDuplicatePhotoReadingInOpenSessionShowsValidationError(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter($ownerId, 'Main water', UtilityType::Water);
        $registerA = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $registerB = new MeterRegister($meter, 'Secondary', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $meter->addRegister($registerA);
        $meter->addRegister($registerB);
        $entityManager->persist($meter);
        $entityManager->flush();

        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        $photoAction = sprintf('/readings/registers/%d/photo', $registerA->getId());
        $token = $this->extractToken($content, $photoAction);
        $photoPath = $this->createTestImage();

        $client->request('POST', $photoAction, [
            '_token' => $token,
            'cropLeft' => '0',
            'cropTop' => '0',
            'cropWidth' => '5000',
            'cropHeight' => '5000',
        ], [
            'photo' => new UploadedFile($photoPath, 'meter.jpg', 'image/jpeg', null, true),
        ]);
        self::assertResponseRedirects();

        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('action="'.$photoAction.'"', $content);
        self::assertStringContainsString('Do potwierdzenia', $content);
        $photoPath = $this->createTestImage();

        $client->request('POST', $photoAction, [
            '_token' => $token,
            'cropLeft' => '0',
            'cropTop' => '0',
            'cropWidth' => '5000',
            'cropHeight' => '5000',
        ], [
            'photo' => new UploadedFile($photoPath, 'meter.jpg', 'image/jpeg', null, true),
        ]);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Dla tego rejestru w tej sesji istnieje już odczyt.', $content);
        self::assertStringContainsString('is-invalid', $content);

        $entityManager->clear();
        self::assertSame(1, $entityManager->getRepository(MeterReading::class)->count([]));
    }

    public function testReadingCanBeCreatedFromPhotoAndConfirmedLater(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter($ownerId, 'Main water', UtilityType::Water);
        $register = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $meter->addRegister($register);
        $entityManager->persist($meter);
        $entityManager->flush();

        $photoPath = $this->createTestImage();

        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        $photoAction = sprintf('/readings/registers/%d/photo', $register->getId());
        $token = $this->extractToken($content, $photoAction);
        self::assertStringNotContainsString(sprintf('id="reading-photo-measured-at-%d"', $register->getId()), $content);

        $client->request('POST', $photoAction, [
            '_token' => $token,
            'cropLeft' => '0',
            'cropTop' => '0',
            'cropWidth' => '5000',
            'cropHeight' => '5000',
        ], [
            'photo' => new UploadedFile($photoPath, 'meter.jpg', 'image/jpeg', null, true),
        ]);

        self::assertResponseRedirects();
        $readingId = $this->extractRedirectReadingId($client->getResponse()->headers->get('Location'));
        self::assertNotNull($readingId);

        $entityManager->clear();
        $reading = $entityManager->find(MeterReading::class, $readingId);
        self::assertInstanceOf(MeterReading::class, $reading);
        self::assertNotNull($reading->getPhoto());
        self::assertSame(1, $entityManager->getRepository(ReadingSession::class)->count([]));
        self::assertSame($reading->getSession(), $reading->getPhoto()->getSession());
        self::assertSame(ReadingSessionStatus::Open, $reading->getSession()->getStatus());

        $client->request('GET', sprintf('/readings/%d/edit', $readingId));
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Zdjęcie', $content);

        $editToken = $this->extractToken($content, sprintf('/readings/%d/edit', $readingId));
        $client->request('POST', sprintf('/readings/%d/edit', $readingId), [
            '_token' => $editToken,
            'confirmedValue' => '123.450000',
            'measuredAt' => '2026-07-11T10:00',
        ]);

        self::assertResponseRedirects('/readings');
        $entityManager->clear();
        $confirmedReading = $entityManager->find(MeterReading::class, $readingId);
        self::assertInstanceOf(MeterReading::class, $confirmedReading);
        self::assertSame(ReadingSessionStatus::Closed, $confirmedReading->getSession()->getStatus());

        $photo = $confirmedReading->getPhoto();
        if ($photo instanceof \App\Entity\MeterPhoto) {
            @unlink(self::getContainer()->getParameter('kernel.project_dir').'/var/'.$photo->getStoragePath());
        }
    }

    public function testReadingEditShowsFieldValidationForInvalidDecimal(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter($ownerId, 'Main water', UtilityType::Water);
        $register = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $meter->addRegister($register);
        $session = new ReadingSession($ownerId, 'Sesja 2026-07-11', 1);
        $reading = new MeterReading($register, $session, null, new \DateTimeImmutable('2026-07-11 10:00:00'));
        $reading->confirm('12.500000', $ownerId);
        $reading->assignSession($session);

        $entityManager->persist($meter);
        $entityManager->persist($session);
        $entityManager->persist($reading);
        $entityManager->flush();

        $client->request('GET', sprintf('/readings/%d/edit', $reading->getId()));
        $content = (string) $client->getResponse()->getContent();
        $token = $this->extractToken($content, sprintf('/readings/%d/edit', $reading->getId()));

        $client->request('POST', sprintf('/readings/%d/edit', $reading->getId()), [
            '_token' => $token,
            'confirmedValue' => 'abc',
            'measuredAt' => '2026-07-11T10:00',
        ]);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Podaj poprawny stan licznika.', $content);
        self::assertStringContainsString('is-invalid', $content);
        self::assertStringContainsString('value="abc"', $content);

        $entityManager->clear();
        $savedReading = $entityManager->find(MeterReading::class, $reading->getId());
        self::assertInstanceOf(MeterReading::class, $savedReading);
        self::assertSame('12.500000', $savedReading->getConfirmedValue());
    }

    public function testReadingPhotoCanStorePhotoSpecificRecognitionArea(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter($ownerId, 'Main water', UtilityType::Water);
        $register = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $meter->addRegister($register);
        $entityManager->persist($meter);
        $entityManager->flush();

        $photoPath = $this->createTestImage();

        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        $photoAction = sprintf('/readings/registers/%d/photo', $register->getId());
        $token = $this->extractToken($content, $photoAction);

        $client->request('POST', $photoAction, [
            '_token' => $token,
            'cropLeft' => '1400',
            'cropTop' => '2100',
            'cropWidth' => '5200',
            'cropHeight' => '1600',
        ], [
            'photo' => new UploadedFile($photoPath, 'meter.jpg', 'image/jpeg', null, true),
        ]);

        self::assertResponseRedirects();

        $entityManager->clear();
        $reading = $entityManager->getRepository(MeterReading::class)->findOneBy([], ['id' => 'DESC']);
        self::assertInstanceOf(MeterReading::class, $reading);
        $photo = $reading->getPhoto();
        self::assertInstanceOf(\App\Entity\MeterPhoto::class, $photo);
        self::assertSame(1400, $photo->getRecognitionAreaLeft());
        self::assertSame(2100, $photo->getRecognitionAreaTop());
        self::assertSame(5200, $photo->getRecognitionAreaWidth());
        self::assertSame(1600, $photo->getRecognitionAreaHeight());
        self::assertSame('image/jpeg', $photo->getMimeType());
        self::assertStringEndsWith('.jpg', $photo->getStoragePath());
        $storedPath = self::getContainer()->getParameter('kernel.project_dir').'/var/'.$photo->getStoragePath();
        self::assertFileExists($storedPath);
        $storedImageInfo = getimagesize($storedPath);
        self::assertIsArray($storedImageInfo);
        self::assertSame(42, $storedImageInfo[0]);
        self::assertSame(7, $storedImageInfo[1]);
        @unlink($storedPath);
    }

    public function testReadingPhotoRequiresSelectedRecognitionArea(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter($ownerId, 'Main water', UtilityType::Water);
        $register = new MeterRegister($meter, 'Main', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $meter->addRegister($register);
        $entityManager->persist($meter);
        $entityManager->flush();

        $photoPath = $this->createTestImage();

        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        $photoAction = sprintf('/readings/registers/%d/photo', $register->getId());
        $token = $this->extractToken($content, $photoAction);

        $client->request('POST', $photoAction, [
            '_token' => $token,
        ], [
            'photo' => new UploadedFile($photoPath, 'meter.jpg', 'image/jpeg', null, true),
        ]);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Zaznacz obszar cyfr na zdjęciu.', $content);
        self::assertStringContainsString('is-invalid', $content);

        $entityManager->clear();
        self::assertSame(0, $entityManager->getRepository(MeterReading::class)->count([]));
    }

    public function testMobileSessionStartsExplicitlyAndOnlyClosesAfterPhotoReview(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter('tomek', 'Prąd', UtilityType::Electricity);
        $day = new MeterRegister($meter, 'Dzień', MeterUnit::KilowattHour);
        $night = new MeterRegister($meter, 'Noc', MeterUnit::KilowattHour);
        $inactive = new MeterRegister($meter, 'Wyłączony', MeterUnit::KilowattHour);
        $inactive->deactivate();
        foreach ([$day, $night, $inactive] as $register) {
            $meter->addRegister($register);
        }
        $manager->persist($meter);
        $manager->flush();
        $this->login($client);

        $client->request('GET', '/readings');
        self::assertSelectorTextContains('form[action="/readings/sessions/open"]', 'Rozpocznij odczyty');
        $client->submitForm('Rozpocznij odczyty');
        $client->followRedirect();
        self::assertSelectorExists('progress[max="2"][value="0"]');
        self::assertSelectorCount(2, 'input[capture="environment"]');
        self::assertSelectorNotExists('#register-'.$inactive->getId().' form');

        $action = '/readings/registers/'.$day->getId().'/photo';
        $token = $this->extractToken((string) $client->getResponse()->getContent(), $action);
        $client->request('POST', $action, [
            '_token' => $token, 'cropLeft' => '0', 'cropTop' => '0',
            'cropWidth' => '10000', 'cropHeight' => '10000',
        ], [
            'photo' => new UploadedFile($this->createTestImage(), 'camera.jpg', 'image/jpeg', null, true),
        ]);
        self::assertResponseRedirects();
        $id = $this->extractRedirectReadingId($client->getResponse()->headers->get('Location'));
        self::assertNotNull($id);
        $client->followRedirect();
        self::assertSelectorExists('img[src="/readings/'.$id.'/photo"]');
        self::assertSelectorExists('input[name="confirmedValue"][inputmode="decimal"]');
        $client->request('GET', '/readings/'.$id.'/photo');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');

        $client->request('GET', '/readings');
        self::assertSelectorExists('progress[value="0"]');
        self::assertSelectorTextContains('#register-'.$day->getId().' a', 'Sprawdź');
        $manual = '/readings/registers/'.$night->getId().'/new';
        $client->request('POST', $manual, [
            '_token' => $this->extractToken((string) $client->getResponse()->getContent(), $manual),
            'confirmedValue' => '45,678', 'measuredAt' => '2026-07-11T10:00',
        ]);
        $client->followRedirect();
        self::assertSelectorExists('progress[value="1"]');
        self::assertSelectorTextContains('#register-'.$night->getId(), '45.678');
        $client->clickLink('Sprawdź');
        $client->submitForm('Potwierdź odczyt', ['confirmedValue' => '60,123']);
        $client->followRedirect();
        self::assertSelectorNotExists('progress');
        self::assertSelectorTextContains('.alert-success', 'Sesja zakończona');
        $reading = self::getContainer()->get(EntityManagerInterface::class)->find(MeterReading::class, $id);
        self::assertSame('60.123000', $reading->getConfirmedValue());
        self::assertTrue($reading->getSession()->isClosed());
        @unlink(self::getContainer()->getParameter('kernel.project_dir').'/var/'.$reading->getPhoto()->getStoragePath());
    }

    public function testAnotherOwnersPhotoCannotBeOpenedByReadingId(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter('other', 'Private', UtilityType::Water);
        $register = new MeterRegister($meter, 'Water', MeterUnit::CubicMeter);
        $meter->addRegister($register);
        $manager->persist($meter);

        $storage = self::getContainer()->get(\App\Service\MeterPhotoStorage::class);
        $photo = $storage->store(
            new UploadedFile($this->createTestImage(), 'camera.jpg', 'image/jpeg', null, true),
            'other', $register, null, new \App\Service\Recognition\RecognitionCrop(0, 0, 10000, 10000),
        );
        try {
            $reading = new MeterReading($register, null, $photo, new \DateTimeImmutable());
            $manager->persist($photo);
            $manager->persist($reading);
            $manager->flush();
            self::assertFileExists($storage->absolutePath($photo));
            self::assertFileDoesNotExist(self::getContainer()->getParameter('kernel.project_dir').'/public/'.$photo->getStoragePath());
            $client->request('GET', '/readings/'.$reading->getId().'/photo');
            self::assertResponseStatusCodeSame(404);
        } finally {
            unlink($storage->absolutePath($photo));
        }
    }

    public function testReplacingPhotoKeepsReadingAndRequiresFreshConfirmation(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->resetDomainData();
        $this->login($client);
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $storage = $container->get(MeterPhotoStorage::class);
        $recognizer = $this->createMock(MeterReadingRecognizerInterface::class);
        $recognizer->expects(self::exactly(3))->method('recognize')->willReturn(
            new RecognitionResult('test', 'mock', '1', [
                new RecognitionCandidateData('100', '100.000000', '0.9000'),
            ], [], ['text' => '100']),
            new RecognitionResult('test', 'mock', '1', [
                new RecognitionCandidateData('25,123', '25.123000', '0.7500'),
            ]),
            new RecognitionResult('test', 'mock', '1', []),
        );
        $container->set(ReadingPhotoWorkflow::class, new ReadingPhotoWorkflow(
            $manager, $storage, $recognizer, $container->get(ReadingSessionManager::class),
        ));

        $meter = new Meter('tomek', 'Kuchnia', UtilityType::Water);
        $register = new MeterRegister($meter, 'Woda', MeterUnit::CubicMeter);
        $meter->addRegister($register);
        $manager->persist($meter);
        $manager->flush();

        $content = static fn (): string => (string) $client->getResponse()->getContent();
        $upload = function (string $url, string $token, int $width = 10000) use ($client): void {
            $client->request('POST', $url, [
                '_token' => $token, 'cropLeft' => '0', 'cropTop' => '0',
                'cropWidth' => (string) $width, 'cropHeight' => '10000',
            ], [
                'photo' => new UploadedFile($this->createTestImage(), 'camera.jpg', 'image/jpeg', null, true),
            ]);
        };
        $client->request('GET', '/readings');
        $create = '/readings/registers/'.$register->getId().'/photo';
        $upload($create, $this->extractToken($content(), $create));
        self::assertResponseRedirects();
        $id = $this->extractRedirectReadingId($client->getResponse()->headers->get('Location'));
        $edit = '/readings/'.$id.'/edit';
        $replace = '/readings/'.$id.'/replace-photo';
        $client->followRedirect();
        self::assertSelectorTextContains('.reading-replace summary', 'Zmień zdjęcie');
        self::assertSelectorExists('.reading-replace input[capture="environment"]');
        self::assertSelectorExists('input[name="confirmedValue"][value="100.000"]');
        $firstToken = $this->extractToken($content(), $replace);
        $oldConfirmation = $this->extractToken($content(), $edit);
        $manager->clear();
        $first = $manager->find(MeterReading::class, $id);
        $originalPhoto = $first->getPhoto()->getId();
        $originalAttempt = $first->getRecognitionCandidate()->getAttempt()->getId();

        $upload($replace, 'invalid');
        self::assertResponseRedirects($edit);
        $upload($replace, $firstToken, 0);
        self::assertResponseRedirects($edit);
        $manager->clear();
        self::assertSame($originalPhoto, $manager->find(MeterReading::class, $id)->getPhoto()->getId());

        $upload($replace, $firstToken, 8000);
        self::assertResponseRedirects($edit);
        $client->followRedirect();
        self::assertSelectorExists('input[name="confirmedValue"][value="25.123"]');
        $secondToken = $this->extractToken($content(), $replace);
        $manager->clear();
        $second = $manager->find(MeterReading::class, $id);
        self::assertNotSame($originalPhoto, $second->getPhoto()->getId());
        self::assertSame(8000, $second->getPhoto()->getRecognitionAreaWidth());
        self::assertSame($first->getSession()->getId(), $second->getSession()->getId());
        self::assertSame($first->getRegister()->getId(), $second->getRegister()->getId());
        self::assertEquals($first->getMeasuredAt(), $second->getMeasuredAt());
        self::assertSame('0.7500', $second->getRecognizedConfidence());
        self::assertSame($second->getPhoto(), $second->getRecognitionCandidate()->getAttempt()->getPhoto());
        self::assertSame(['text' => '100'], $manager->find(RecognitionAttempt::class, $originalAttempt)->getRawResult());

        $upload($replace, $firstToken);
        self::assertResponseRedirects($edit);
        $client->request('POST', $edit, [
            '_token' => $oldConfirmation, 'confirmedValue' => '100', 'measuredAt' => '2026-07-11T10:00',
        ]);
        self::assertResponseIsSuccessful();
        $upload($replace, $secondToken, 5000);
        self::assertResponseRedirects($edit);
        $client->followRedirect();
        $manager->clear();
        $third = $manager->find(MeterReading::class, $id);
        self::assertNull($third->getRecognitionCandidate());
        self::assertNull($third->getRecognizedValue());
        self::assertNull($third->getRecognizedConfidence());
        self::assertNull($third->getConfirmedValue());
        self::assertTrue($third->getSession()->isOpen());
        self::assertSame(0, $third->getSession()->getConfirmedReadingCount());
        self::assertSame(1, $manager->getRepository(MeterReading::class)->count([]));
        self::assertSame(3, $manager->getRepository(RecognitionAttempt::class)->count([]));

        $client->submitForm('Potwierdź odczyt', ['confirmedValue' => '25,125']);
        self::assertResponseRedirects('/readings');
        $upload($replace, $secondToken);
        self::assertResponseStatusCodeSame(404);
        $manager->clear();
        $confirmed = $manager->find(MeterReading::class, $id);
        self::assertSame('25.125000', $confirmed->getConfirmedValue());
        self::assertTrue($confirmed->getSession()->isClosed());
        $photos = $manager->getRepository(MeterPhoto::class)->findBy(['session' => $confirmed->getSession()]);
        self::assertCount(3, $photos);
        foreach ($photos as $photo) {
            unlink($storage->absolutePath($photo));
        }
    }

    private function resetDomainData(): void
    {
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement('TRUNCATE meter_reading, reading_session, meter_register, meter, meter_photo, recognition_candidate, recognition_attempt, calculated_meter_component, calculated_meter RESTART IDENTITY CASCADE');
        if ($connection->isTransactionActive()) {
            $connection->commit();
        }
    }

    private function login($client): void
    {
        $client->request('GET', '/login');
        $client->submitForm('Zaloguj', [
            '_username' => 'tomek',
            '_password' => 'k88050115213',
        ]);

        self::assertResponseRedirects('/meters');
    }

    private function extractToken(string $content, string $action): string
    {
        $matches = [];
        self::assertSame(
            1,
            preg_match(
                '~<form[^>]+action="'.preg_quote($action, '~').'"[^>]*>.*?<input[^>]+name="_token"[^>]+value="([^"]+)"~s',
                $content,
                $matches,
            ),
        );

        return $matches[1];
    }

    private function extractRedirectReadingId(?string $location): ?int
    {
        if (!is_string($location)) {
            return null;
        }

        if (!preg_match('~/readings/(\d+)/edit~', $location, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    private function createTestImage(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'meterly-photo-');
        self::assertIsString($path);

        $image = imagecreatetruecolor(80, 40);
        self::assertInstanceOf(\GdImage::class, $image);

        $background = imagecolorallocate($image, 255, 255, 255);
        self::assertIsInt($background);
        imagefilledrectangle($image, 0, 0, 79, 39, $background);

        $text = imagecolorallocate($image, 20, 20, 20);
        self::assertIsInt($text);
        imagestring($image, 5, 8, 12, '1474', $text);
        imagejpeg($image, $path, 90);

        return $path;
    }
}
