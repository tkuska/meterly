<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Meter;
use App\Entity\MeterRegister;
use App\Enum\MeterRegisterKind;
use App\Enum\MeterUnit;
use App\Enum\UtilityType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CalculatedMeterControllerTest extends WebTestCase
{
    public function testVirtualMeterValidationKeepsFormStateForOverlap(): void
    {
        $client = self::createClient();
        $this->resetDomainData();
        $this->login($client);
        $ownerId = 'tomek';

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $meter = new Meter($ownerId, 'Main water', UtilityType::Water);
        $register = new MeterRegister($meter, 'Główny', MeterUnit::CubicMeter, 3, MeterRegisterKind::General);
        $meter->addRegister($register);
        $entityManager->persist($meter);
        $entityManager->flush();

        $client->request('GET', '/virtual-meters/new');
        self::assertSelectorCount(2, 'optgroup[label="Woda"]');
        $content = (string) $client->getResponse()->getContent();
        $token = $this->extractToken($content, '/virtual-meters/new');

        $client->request('POST', '/virtual-meters/new', [
            '_token' => $token,
            'name' => 'Difference',
            'unit' => MeterUnit::CubicMeter->value,
            'scale' => '4',
            'positiveSourceIds' => [(string) $register->getId()],
            'negativeSourceIds' => [(string) $register->getId()],
        ]);

        self::assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Ten sam rejestr nie może być jednocześnie dodatni i ujemny.', $content);
        self::assertStringContainsString('value="Difference"', $content);
        self::assertStringContainsString('name="scale"', $content);
        self::assertStringContainsString('value="4"', $content);
        self::assertSame(2, substr_count($content, sprintf('value="%d" selected', $register->getId())));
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
            preg_match('~<form[^>]+action="'.preg_quote($action, '~').'"[^>]*>.*?<input[^>]+name="_token"[^>]+value="([^"]+)"~s', $content, $matches),
        );

        return $matches[1];
    }
}
