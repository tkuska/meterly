<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Meter;
use App\Entity\MeterPhoto;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\ReadingSession;
use App\Entity\RecognitionAttempt;
use App\Entity\RecognitionCandidate;
use App\Enum\MeterReadingStatus;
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
        self::assertSelectorTextContains('.reading-item > .reading-actions .reading-confirmed-actions button[disabled]', 'Edytuj odczyt');
        self::assertSelectorTextContains('.reading-item table tbody td:last-child', 'Sesja zamknięta');
        self::assertSelectorNotExists('.reading-item table button[disabled]');
        self::assertSelectorNotExists('a[href="/readings/'.$readingId.'/edit"]');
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
        self::assertSelectorTextContains('.reading-confirmed-actions a[href="/readings/'.$readingId.'/edit"]', 'Edytuj odczyt');
        self::assertSelectorExists('.reading-item table a[href="/readings/'.$readingId.'/edit"]');
        self::assertSelectorNotExists('.reading-item button[disabled][aria-label^="Edytuj odczyt"]');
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

    public function testLastManualReadingCanBeCorrectedUntilExplicitSessionClose(): void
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
        self::assertSame(ReadingSessionStatus::Open, $reading->getSession()->getStatus());
        self::assertNull($reading->getSession()->getClosedAt());
        self::assertSame(1, $reading->getSession()->getExpectedReadingCount());
        self::assertSame(1, $reading->getSession()->getReadings()->count());

        $client->request('GET', '/readings');
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('12.500', $content);
        self::assertStringNotContainsString('12.500000', $content);
        self::assertSelectorExists('progress[max="1"][value="1"]');
        self::assertSelectorNotExists('a[href$="/photo"]');
        self::assertSelectorTextContains('.reading-confirmed-actions a[href="/readings/'.$reading->getId().'/edit"]', 'Edytuj odczyt');
        $editPage = $client->clickLink('Edytuj odczyt');
        $staleForm = $editPage->selectButton('Zapisz zmiany')->form(['confirmedValue' => '999']);
        self::assertSelectorExists('input[name="confirmedValue"][value="12.500"]');
        self::assertSelectorExists('.reading-review form > div > input[type="datetime-local"][name="measuredAt"][value="2026-07-11T10:00"]:not([disabled]):not([readonly])');
        self::assertSelectorNotExists('.reading-review details input[name="measuredAt"]');
        self::assertSelectorTextContains('.reading-review form > div:has(input[name="measuredAt"]) + button[type="submit"]', 'Zapisz zmiany');
        $client->submitForm('Zapisz zmiany', ['confirmedValue' => '1,250', 'measuredAt' => '2026-07-11T10:26']);
        self::assertResponseRedirects('/readings');
        $client->followRedirect();
        self::assertSelectorTextContains('.reading-done', '1.250 m3');
        self::assertSelectorCount(1, 'form[action="/readings/sessions/close"]');
        $client->submitForm('Zakończ sesję');
        self::assertResponseRedirects('/readings');
        $client->followRedirect();
        self::assertSelectorNotExists('progress');
        self::assertSelectorNotExists('a[href$="/edit"]');
        self::assertSelectorTextContains('.reading-item .reading-name', 'Ostatni odczyt 1.250 m3');
        self::assertSelectorExists('.reading-confirmed-actions button[type="button"][disabled]:not([href])');
        $client->submit($staleForm);
        self::assertResponseRedirects('/readings');
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Edycja wpisów jest możliwa tylko w otwartej sesji.');

        $entityManager->clear();
        $saved = $entityManager->find(MeterReading::class, $reading->getId());
        self::assertSame('1.250000', $saved->getConfirmedValue());
        self::assertSame('2026-07-11 10:26', $saved->getMeasuredAt()->format('Y-m-d H:i'));
        self::assertTrue($saved->getSession()->isClosed());
        self::assertSame(1, $saved->getSession()->getReadings()->count());
        self::assertEquals($saved->getMeasuredAt(), $saved->getSession()->getPeriodEnd());

        $client->submitForm('Zapisz odczyt', ['confirmedValue' => '1,350', 'measuredAt' => '2026-07-12T10:00']);
        $client->followRedirect();
        self::assertSelectorTextContains('.reading-confirmed-actions a', 'Edytuj odczyt');
        self::assertSelectorNotExists('a[href="/readings/'.$reading->getId().'/edit"]');
        self::assertSelectorCount(1, '.reading-item table a[href$="/edit"]');
        self::assertSelectorNotExists('.reading-item table button[disabled]');
    }

    public function testEarlyCloseStillDiscardsEmptySessionsAndMarksPartialOnesIncomplete(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter('tomek', 'Prąd', UtilityType::Electricity);
        $meter->addRegister(new MeterRegister($meter, 'Dzień', MeterUnit::KilowattHour, 0));
        $meter->addRegister(new MeterRegister($meter, 'Noc', MeterUnit::KilowattHour, 0));
        $manager->persist($meter);
        $manager->flush();

        $client->request('GET', '/readings');
        $client->submitForm('Rozpocznij odczyty');
        $emptySessionPage = $client->followRedirect();
        $oldCloseForm = $emptySessionPage->selectButton('Zakończ wcześniej')->form();
        $client->submitForm('Zakończ wcześniej');
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Pusta sesja została usunięta.');
        self::assertSame(0, $manager->getRepository(ReadingSession::class)->count([]));

        $client->submitForm('Zapisz odczyt', ['confirmedValue' => '123', 'measuredAt' => '2026-07-11T10:00']);
        self::assertResponseRedirects('/readings');
        $client->submit($oldCloseForm);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/readings');
        self::assertSelectorExists('progress[max="2"][value="1"]');
        $client->clickLink('Edytuj odczyt');
        $client->submitForm('Zapisz zmiany', ['confirmedValue' => '124', 'measuredAt' => '2026-07-11T10:15']);
        $client->followRedirect();
        self::assertSelectorExists('progress[max="2"][value="1"]');
        self::assertSelectorTextContains('.reading-done', '124 kWh');
        $client->submitForm('Zakończ wcześniej');
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Sesja została zamknięta jako niekompletna.');
        self::assertSelectorExists('.reading-confirmed-actions button[disabled]');
        self::assertSelectorNotExists('.reading-item a[href$="/edit"]');
        $manager->clear();
        $session = $manager->getRepository(ReadingSession::class)->findOneBy(['ownerId' => 'tomek']);
        self::assertTrue($session->isIncomplete());
        self::assertSame('2026-07-11 10:15', $session->getPeriodEnd()->format('Y-m-d H:i'));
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
        $errorId = 'value-'.$register->getId().'-error';
        self::assertSelectorTextContains('#'.$errorId, 'Stan licznika nie może być mniejszy niż poprzedni odczyt. Wcześniej zapisano 12.500 m3.');
        self::assertSelectorExists('input.is-invalid[aria-describedby="'.$errorId.'"]');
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

    public function testMeterSelectionShowsOnlyTheLastConfirmedStateOfEachRegisterWithoutDate(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter('tomek', 'Prąd', UtilityType::Electricity);
        $day = new MeterRegister($meter, 'Dzień', MeterUnit::KilowattHour, 2);
        $night = new MeterRegister($meter, 'Noc', MeterUnit::KilowattHour, 0);
        $empty = new MeterRegister($meter, 'Nowy', MeterUnit::KilowattHour, 0);
        $meter->addRegister($day);
        $meter->addRegister($night);
        $meter->addRegister($empty);
        $manager->persist($meter);
        foreach ([
            [$day, '2026-07-12', '124.250000'],
            [$day, '2026-07-11', '123.000000'],
            [$night, '2026-07-13', '0.000000'],
        ] as [$register, $date, $value]) {
            $reading = new MeterReading($register, null, null, new \DateTimeImmutable($date));
            $reading->confirm($value, 'tomek');
            $manager->persist($reading);
        }
        $manager->persist(new MeterReading($day, null, null, new \DateTimeImmutable('2026-07-14')));
        $manager->flush();
        $manager->clear();

        $client->request('GET', '/readings');
        $client->submitForm('Rozpocznij odczyty');
        $page = $client->followRedirect();
        self::assertSelectorTextContains('section:has(> .reading-list) > h2', 'Wybierz licznik');
        self::assertSelectorExists('progress[max="3"][value="0"]');
        self::assertSame('Ostatni odczyt 124.25 kWh', $page->filter('#register-'.$day->getId().' summary .reading-last')->text());
        self::assertSame('Ostatni odczyt 0 kWh', $page->filter('#register-'.$night->getId().' summary .reading-last')->text());
        self::assertSelectorNotExists('#register-'.$empty->getId().' summary .reading-last');
        self::assertSelectorNotExists('.reading-confirmed-actions');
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
        self::assertSame(ReadingSessionStatus::Open, $confirmedReading->getSession()->getStatus());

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

    public function testPhotoConfirmationAndCorrectionCompareWithPreviousMeasurementAndPreserveRecognition(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter('tomek', 'Kuchnia', UtilityType::Water);
        $register = new MeterRegister($meter, 'Woda', MeterUnit::CubicMeter, 3);
        $meter->addRegister($register);
        $manager->persist($meter);
        foreach (['10:00:12' => '12.050', '09:00:00' => '10.123', '11:00:00' => '18.500'] as $time => $value) {
            $other = new MeterReading($register, null, null, new \DateTimeImmutable('2026-07-11 '.$time));
            $other->confirm($value, 'tomek');
            $manager->persist($other);
        }
        $manager->persist(new MeterReading($register, null, null, new \DateTimeImmutable('2026-07-11 10:00:20')));

        $session = new ReadingSession('tomek', 'Lipiec', 1);
        $photo = new MeterPhoto('tomek', $register, $session, 'meter-photos/test.jpg', 'image/jpeg', 123, str_repeat('a', 64));
        $attempt = new RecognitionAttempt($photo);
        $attempt->markSucceeded('test', 'mock', '1', ['text' => '12555']);
        $candidate = new RecognitionCandidate($attempt, '12555', '12555.000000', '0.7500', 1);
        $attempt->addCandidate($candidate);
        $measuredAt = new \DateTimeImmutable('2026-07-11 10:00:42');
        $reading = new MeterReading($register, $session, $photo, $measuredAt);
        $reading->setRecognitionCandidate($candidate);
        $manager->persist($session);
        $manager->persist($photo);
        $manager->persist($attempt);
        $manager->persist($reading);
        $manager->flush();
        $edit = '/readings/'.$reading->getId().'/edit';

        $client->request('GET', $edit);
        $client->submitForm('Potwierdź odczyt', ['confirmedValue' => '12,049']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#confirmedValue-error', 'Wcześniej zapisano 12.050 m3.');
        self::assertSelectorExists('input.is-invalid[aria-describedby="confirmedValue-error"][value="12,049"]');
        $client->submitForm('Potwierdź odczyt', ['confirmedValue' => '12555']);
        $client->followRedirect();
        self::assertSelectorTextContains('.reading-done', '12555.000 m3');
        $client->clickLink('Edytuj odczyt');
        self::assertSelectorNotExists('.reading-replace');
        self::assertSelectorExists('img[src="/readings/'.$reading->getId().'/photo"]');
        $client->submitForm('Zapisz zmiany', ['confirmedValue' => '12,049']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#confirmedValue-error', 'Wcześniej zapisano 12.050 m3.');
        $manager->clear();
        self::assertSame('12555.000000', $manager->find(MeterReading::class, $reading->getId())->getConfirmedValue());

        $client->submitForm('Zapisz zmiany', ['confirmedValue' => '12,555']);
        $client->followRedirect();
        self::assertSelectorTextContains('.reading-done', '12.555 m3');
        self::assertSelectorExists('progress[max="1"][value="1"]');
        $manager->clear();
        $saved = $manager->find(MeterReading::class, $reading->getId());
        self::assertTrue($saved->getSession()->isOpen());
        self::assertSame(1, $saved->getSession()->getReadings()->count());
        self::assertSame(MeterReadingStatus::Confirmed, $saved->getStatus());
        self::assertSame('12.555000', $saved->getConfirmedValue());
        self::assertEquals($measuredAt, $saved->getMeasuredAt());
        self::assertSame($photo->getId(), $saved->getPhoto()->getId());
        self::assertSame($candidate->getId(), $saved->getRecognitionCandidate()->getId());
        self::assertSame(['text' => '12555'], $saved->getRecognitionCandidate()->getAttempt()->getRawResult());
        self::assertSame('12555.000000', $saved->getRecognizedValue());
        self::assertSame('0.7500', $saved->getRecognizedConfidence());
        self::assertTrue($saved->wasCorrected());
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
        $original = $photo->getOriginalPhoto();
        self::assertNotNull($original);
        $storage = self::getContainer()->get(MeterPhotoStorage::class);
        self::assertFileEquals($photoPath, $storage->absolutePath($original));
        $storage->discardUpload($photo, includeNewOriginal: true);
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

    public function testMobileSessionKeepsPhotoAvailableBeforeAndAfterExplicitClose(): void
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
        self::assertSelectorTextContains('form[action="/readings/sessions/close"]', 'Zakończ wcześniej');
        $client->clickLink('Sprawdź');
        $client->submitForm('Potwierdź odczyt', ['confirmedValue' => '60,123']);
        $client->followRedirect();
        self::assertSelectorExists('progress[max="2"][value="2"]');
        self::assertSelectorTextContains('article#register-'.$day->getId().' .reading-actions > div a[href="/readings/'.$id.'/photo"]', 'Pokaż zdjęcie');
        self::assertSelectorNotExists('#register-'.$night->getId().' a[href$="/photo"]');
        self::assertSelectorTextContains('form[action="/readings/sessions/close"]', 'Zakończ sesję');
        $client->submitForm('Zakończ sesję');
        $client->followRedirect();
        self::assertSelectorNotExists('progress');
        self::assertSelectorTextContains('.alert-success', 'Sesja została zamknięta.');
        self::assertSelectorNotExists('a[href="/readings/'.$id.'/edit"]');
        self::assertSelectorExists('#register-'.$day->getId().' .reading-confirmed-actions button[disabled]');
        self::assertSelectorTextContains('#register-'.$day->getId().' .reading-confirmed-actions a[href="/readings/'.$id.'/photo"]', 'Pokaż zdjęcie');
        self::assertSelectorTextContains('table a[href="/readings/'.$id.'/photo"]', 'Pokaż zdjęcie');
        $client->clickLink('Pokaż zdjęcie');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $reading = self::getContainer()->get(EntityManagerInterface::class)->find(MeterReading::class, $id);
        self::assertSame('60.123000', $reading->getConfirmedValue());
        self::assertTrue($reading->getSession()->isClosed());
        @unlink(self::getContainer()->getParameter('kernel.project_dir').'/var/'.$reading->getPhoto()->getStoragePath());
    }

    public function testAnotherOwnersConfirmedReadingCannotBeEditedOrViewedByReadingId(): void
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
            $session = new ReadingSession('other', 'Private', 1);
            $reading = new MeterReading($register, $session, $photo, new \DateTimeImmutable());
            $reading->confirm('123.000000', 'other');
            $manager->persist($session);
            $manager->persist($photo);
            $manager->persist($reading);
            $manager->flush();
            self::assertFileExists($storage->absolutePath($photo));
            self::assertFileDoesNotExist(self::getContainer()->getParameter('kernel.project_dir').'/public/'.$photo->getStoragePath());
            $client->request('GET', '/readings/'.$reading->getId().'/photo');
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', '/readings/'.$reading->getId().'/photo?original=1');
            self::assertResponseStatusCodeSame(404);
            $client->request('POST', '/readings/'.$reading->getId().'/edit-photo');
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', '/readings/'.$reading->getId().'/edit');
            self::assertResponseStatusCodeSame(404);
            $client->request('POST', '/readings/'.$reading->getId().'/edit', ['confirmedValue' => '999']);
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
        self::assertTrue($confirmed->getSession()->isOpen());
        self::assertFalse($confirmed->canReplacePhoto());
        $photos = $manager->getRepository(MeterPhoto::class)->findBy(['session' => $confirmed->getSession()]);
        self::assertCount(5, $photos);
        self::assertCount(3, array_filter($photos, static fn (MeterPhoto $photo) => $photo->getOriginalPhoto() === null));
        foreach ($photos as $photo) {
            unlink($storage->absolutePath($photo));
        }
    }

    public function testInlineCropUsesOriginalAndPreservesConfirmationAndRecognitionHistory(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->resetDomainData();
        $this->login($client);
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $storage = $container->get(MeterPhotoStorage::class);
        $recognizer = $this->createMock(MeterReadingRecognizerInterface::class);
        $recognizer->expects(self::exactly(4))->method('recognize')->willReturnCallback(
            static function (string $path): RecognitionResult {
                $width = getimagesize($path)[0];
                if ($width === 8) {
                    return new RecognitionResult('test', 'mock', '1', []);
                }

                return new RecognitionResult('test', 'mock', '1', [
                    new RecognitionCandidateData((string) $width, $width.'.000000', '0.8500'),
                ], [], ['width' => $width]);
            },
        );
        $container->set(ReadingPhotoWorkflow::class, new ReadingPhotoWorkflow(
            $manager, $storage, $recognizer, $container->get(ReadingSessionManager::class),
        ));
        $meter = new Meter('tomek', 'Kuchnia', UtilityType::Water);
        $register = new MeterRegister($meter, 'Woda', MeterUnit::CubicMeter);
        $meter->addRegister($register);
        $manager->persist($meter);
        $manager->flush();

        $client->request('GET', '/readings');
        self::assertSelectorNotExists('form.capture input[type="checkbox"]');
        $upload = '/readings/registers/'.$register->getId().'/photo';
        $path = $this->createTestImage();
        $client->request('POST', $upload, [
            '_token' => $this->extractToken((string) $client->getResponse()->getContent(), $upload),
            'cropLeft' => '0', 'cropTop' => '0', 'cropWidth' => '5000', 'cropHeight' => '10000',
        ], ['photo' => new UploadedFile($path, 'camera.jpg', 'image/jpeg', null, true)]);
        $id = $this->extractRedirectReadingId($client->getResponse()->headers->get('Location'));
        $base = '/readings/'.$id;
        $client->followRedirect();
        self::assertSelectorExists('form[action$="/edit-photo"] .photo-stage img[src="'.$base.'/photo?original=1"]');
        self::assertSelectorNotExists('.photo-editor dialog, dialog.photo-editor, input[name="rotation"]');
        self::assertSelectorExists('input[name="confirmedValue"][value="40.000"]');
        $form = $client->getCrawler()->selectButton('Zapisz kadr')->form();
        $client->submit($form, ['cropWidth' => '7500']);
        self::assertResponseRedirects($base.'/edit');
        $client->followRedirect();
        self::assertSelectorExists('input[name="confirmedValue"][value="40.000"]');
        self::assertSelectorTextContains('button[type="button"][data-ocr-value="60.000"]', 'Aktualizuj');
        self::assertSelectorTextContains('.reading-suggestion', '60.000 m3');
        $client->submitForm('Potwierdź odczyt', ['confirmedValue' => '61']);
        self::assertResponseRedirects('/readings');
        $manager->clear();
        $confirmed = $manager->find(MeterReading::class, $id);
        $source = $confirmed->getPhoto()->getOriginalPhoto();
        self::assertFileEquals($path, $storage->absolutePath($source));
        $client->request('GET', $base.'/photo?original=1');
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertFileEquals($path, $client->getResponse()->getFile()->getPathname());
        $client->request('GET', $base.'/edit');
        self::assertSelectorNotExists('form[action$="/replace-photo"]');
        $crop = $client->getCrawler()->selectButton('Zapisz kadr')->form();
        $client->submit($crop, ['cropLeft' => '9000', 'cropWidth' => '2000']);
        $client->followRedirect();
        self::assertSelectorExists('input[name="cropWidth"][value="7500"]');
        $client->submitForm('Zapisz kadr', ['cropLeft' => '1000', 'cropWidth' => '9000', 'cropHeight' => '5000']);
        $client->followRedirect();
        self::assertSelectorExists('input[name="cropLeft"][value="1000"]');
        self::assertSelectorExists('input[name="confirmedValue"][value="61.000"]');
        self::assertSelectorTextContains('button[type="button"][data-ocr-value="72.000"]', 'Aktualizuj');
        self::assertSelectorTextContains('.reading-suggestion', 'Pewność OCR 85%');
        $client->submit($crop, ['cropLeft' => '0', 'cropWidth' => '10000']);
        $client->followRedirect();
        self::assertSelectorExists('input[name="cropWidth"][value="9000"]');
        $manager->clear();
        $edited = $manager->find(MeterReading::class, $id);
        self::assertSame($source->getId(), $edited->getPhoto()->getOriginalPhoto()->getId());
        self::assertSame([72, 20], array_slice(getimagesize($storage->absolutePath($edited->getPhoto())), 0, 2));
        self::assertSame('61.000000', $edited->getConfirmedValue());
        self::assertTrue($edited->wasCorrected());
        self::assertEquals($confirmed->getConfirmedAt(), $edited->getConfirmedAt());
        self::assertEquals($confirmed->getMeasuredAt(), $edited->getMeasuredAt());
        self::assertSame(['width' => 60], $edited->getRecognitionCandidate()->getAttempt()->getRawResult());
        self::assertSame(3, $manager->getRepository(RecognitionAttempt::class)->count([]));
        $client->submitForm('Zapisz kadr', ['cropWidth' => '1000']);
        $client->followRedirect();
        self::assertSelectorNotExists('[data-ocr-value]');
        self::assertSelectorTextContains('.reading-review', 'Nie rozpoznano stanu z tego kadru.');
        self::assertSelectorExists('input[name="confirmedValue"][value="61.000"]');
        $manager->clear();
        $manager->find(MeterReading::class, $id)->getSession()->closeComplete();
        $manager->flush();
        $client->request('POST', $base.'/edit-photo');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', $base.'/photo?original=1');
        self::assertResponseStatusCodeSame(404);
        foreach ($manager->getRepository(MeterPhoto::class)->findAll() as $photo) {
            $storage->discardUpload($photo);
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
