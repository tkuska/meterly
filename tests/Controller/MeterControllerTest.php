<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Meter;
use App\Entity\MeterRegister;
use App\Enum\MeterUnit;
use App\Enum\UtilityType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class MeterControllerTest extends WebTestCase
{
    public function testMeterCanBeCreatedWithSymfonyForm(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);

        $client->request('GET', '/meters/new');
        self::assertResponseIsSuccessful();

        self::assertSelectorTextContains('select[name="utilityType"] option[value="electricity"]', 'Prąd');
        $client->submitForm('Dodaj', [
            'name' => 'Woda główna',
            'utilityType' => UtilityType::Water->value,
            'serialNumber' => 'ABC-123',
            'unit' => MeterUnit::CubicMeter->value,
            'isHiddenInConsumption' => '1',
        ]);

        self::assertResponseRedirects('/meters/1');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = $entityManager->getRepository(Meter::class)->findOneBy(['name' => 'Woda główna']);
        self::assertInstanceOf(Meter::class, $meter);
        self::assertSame('ABC-123', $meter->getSerialNumber());

        $register = $entityManager->getRepository(MeterRegister::class)->findOneBy(['meter' => $meter]);
        self::assertInstanceOf(MeterRegister::class, $register);
        self::assertSame('Główny', $register->getName());
        self::assertSame(MeterUnit::CubicMeter, $register->getUnit());
        self::assertTrue($register->isHiddenInConsumption());
    }

    public function testMeterFormShowsValidationErrorForMissingName(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);

        $client->request('GET', '/meters/new');
        $client->submitForm('Dodaj', [
            'name' => '',
            'utilityType' => UtilityType::Water->value,
            'unit' => MeterUnit::CubicMeter->value,
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Podaj nazwę licznika.', (string) $client->getResponse()->getContent());

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(0, $entityManager->getRepository(Meter::class)->count([]));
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
}
