<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\ReadingSession;
use App\Enum\MeterRegisterKind;
use App\Enum\MeterUnit;
use App\Enum\ReadingSessionStatus;
use App\Enum\UtilityType;
use Doctrine\ORM\EntityManagerInterface;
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
            'confirmedValue' => '11.000000',
            'measuredAt' => '2026-07-11T11:00',
        ]);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Dla tego rejestru w tej sesji istnieje już odczyt.', $content);
        self::assertStringContainsString('value="11.000000"', $content);
        self::assertStringContainsString('2026-07-11T11:00', $content);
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
}
