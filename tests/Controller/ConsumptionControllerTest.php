<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\CalculatedMeter;
use App\Entity\CalculatedMeterComponent;
use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\ReadingSession;
use App\Enum\MeterUnit;
use App\Enum\UtilityType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ConsumptionControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('TRUNCATE meter, reading_session, calculated_meter CASCADE');
        $provider = self::getContainer()->get('security.user.provider.concrete.users_in_memory');
        $this->client->loginUser($provider->loadUserByIdentifier('tomek'));
    }

    protected function tearDown(): void
    {
        if (isset($this->em) && $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }
        parent::tearDown();
    }

    public function testMeterCardsUsePolishLabelsAndLatestConfirmedMeasurementPerRegister(): void
    {
        $day = $this->register('Kuchnia', UtilityType::Electricity);
        $meter = $day->getMeter();
        $meter->addRegister($night = new MeterRegister($meter, 'Noc', MeterUnit::KilowattHour, 0));
        $this->register('Ogród', UtilityType::Water);
        $this->register('Kotłownia', UtilityType::Heat);
        $this->register('Gazomierz', UtilityType::Gas);
        $foreign = $this->register('Obcy licznik', UtilityType::Water, 'other');
        $this->session('Późniejszy pomiar', '2026-03-01', [[$day, '25.125'], [$night, '0']]);
        $this->session('Dopisany później', '2026-02-01', [[$day, '21']]);
        $this->em->persist(new MeterReading($day, null, null, new \DateTimeImmutable('2026-04-01')));
        $this->em->flush();
        $this->em->clear();

        $this->client->request('GET', '/meters');
        self::assertResponseIsSuccessful();
        foreach (['water' => ['Woda', 'droplet'], 'electricity' => ['Prąd', 'lightning-charge'],
            'heat' => ['Ciepło', 'thermometer-half'], 'gas' => ['Gaz', 'fire']] as $type => [$label, $icon]) {
            self::assertSelectorTextContains("#meters-$type .meter-card", $label);
            self::assertSelectorExists("#meters-$type .reading-symbol .bi-$icon");
        }
        self::assertSelectorTextNotContains('main', 'Obcy licznik');
        self::assertSelectorTextContains('#meters-water', 'Brak potwierdzonego odczytu');
        self::assertSelectorTextContains('#meters-electricity', '25.125 kWh');
        self::assertSelectorTextContains('#meters-electricity', '0 kWh');
        self::assertSelectorTextContains('#meters-electricity time', '01.03.2026');
        self::assertSelectorTextNotContains('#meters-electricity', '21.000');

        $this->client->request('GET', '/meters/'.$meter->getId());
        self::assertSelectorCount(2, '.meter-chart');
        self::assertSelectorTextContains('#zuzycie-'.$day->getId(), '4.125 kWh');
        self::assertSelectorTextContains('#zuzycie-'.$night->getId(), 'Wykres pojawi się');
        $this->client->request('GET', '/meters/'.$foreign->getMeter()->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testChartUsesClosedSessionsAndDistinguishesZeroFromFallingReadings(): void
    {
        $register = $this->register('Podwórko', UtilityType::Water);
        $this->session('Start', '2026-01-01', [[$register, '10']]);
        $this->session('Bez zmian', '2026-02-01', [[$register, '10']]);
        $this->session('Spadek', '2026-03-01', [[$register, '8']]);
        $open = new ReadingSession('tomek', 'Otwarta', 2);
        $reading = new MeterReading($register, $open, null, new \DateTimeImmutable('2026-04-01'));
        $reading->confirm('12', 'tomek');
        $this->em->persist($open);
        $this->em->persist($reading);
        $this->em->flush();
        $this->em->clear();

        $this->client->request('GET', '/meters');
        self::assertSelectorTextContains('.meter-value', '12.000 m3');
        $page = $this->client->request('GET', '/consumption');
        $link = $page->filter('thead a')->link();
        self::assertStringEndsWith('#zuzycie-'.$register->getId(), $link->getUri());
        $this->client->click($link);
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '.chart-point');
        self::assertSelectorTextContains('.chart-point:first-child', '0.000 m3');
        self::assertSelectorExists('.chart-point:last-child[data-value=""][data-warning*="niższy"]');
        self::assertSelectorTextNotContains('.meter-chart', '01.04.2026');
    }

    public function testEachUtilityHasItsOwnColumnsPeriodsAndDatesEvenInTheSameSession(): void
    {
        $power = $this->register('Kuchnia', UtilityType::Electricity);
        $water = $this->register('Ogród', UtilityType::Water);
        $heat = $this->register('Kotłownia', UtilityType::Heat);
        $this->register('Obcy gaz', UtilityType::Gas, 'other');
        $this->session('Początek wody', '2026-01-01', [[$water, '100']]);
        $this->session('Początek prądu', '2026-01-07', [[$power, '20']]);
        $this->session('Wspólny odczyt', '2026-02-01', [[$water, '103'], [$power, '60'], [$heat, '12']]);
        $this->session('Tylko woda', '2026-03-01', [[$water, '107']]);
        $this->session('Tylko ciepło', '2026-03-01', [[$heat, '14']]);
        $this->em->flush();
        $this->em->clear();

        $page = $this->client->request('GET', '/consumption');
        self::assertResponseIsSuccessful();
        self::assertSame(['Woda', 'Prąd', 'Ciepło'], $page->filter('main nav a')->extract(['_text']));
        self::assertSelectorTextContains('main [aria-current="page"]', 'Woda');
        self::assertSelectorCount(2, 'thead th');
        self::assertSelectorTextContains('thead', 'Ogród');
        self::assertSelectorCount(2, 'tbody tr');
        self::assertSelectorTextContains('tbody tr:first-child', 'Tylko woda');
        self::assertSelectorTextContains('tbody tr:last-child', '3.000 m3');
        self::assertSelectorTextNotContains('tbody', 'Tylko ciepło');

        $this->client->clickLink('Prąd');
        self::assertSelectorTextContains('main [aria-current="page"]', 'Prąd');
        self::assertSelectorTextContains('thead', 'Kuchnia');
        self::assertSelectorCount(2, 'thead th');
        self::assertSelectorCount(1, 'tbody tr');
        self::assertSelectorTextContains('tbody', 'Wspólny odczyt');
        self::assertSelectorTextContains('tbody', '40.000 kWh');
        self::assertSelectorTextContains('tbody', '2026-01-07');
        self::assertSelectorTextNotContains('tbody', '2026-01-01');

        $this->client->request('GET', '/consumption?type=heat');
        self::assertSelectorTextContains('thead', 'Kotłownia');
        self::assertSelectorCount(1, 'tbody tr');
        self::assertSelectorTextContains('tbody', 'Tylko ciepło');
        self::assertSelectorTextContains('tbody', '2.000 Gj');
    }

    public function testVirtualMetersFollowTheirSourcesEvenWhenUnitsMatch(): void
    {
        $water = $this->register('Studnia', UtilityType::Water);
        $gas = $this->register('Gazomierz', UtilityType::Gas);
        $this->session('Start', '2026-01-01', [[$water, '20'], [$gas, '40']]);
        $this->session('Koniec', '2026-02-01', [[$water, '25'], [$gas, '46']]);
        $source = new CalculatedMeter('tomek', 'Ukryty', MeterUnit::CubicMeter, isHiddenInConsumption: true);
        $source->addComponent(new CalculatedMeterComponent($source, $water, null, '1', 0));
        $derived = new CalculatedMeter('tomek', 'Podwojona woda', MeterUnit::CubicMeter);
        $derived->addComponent(new CalculatedMeterComponent($derived, null, $source, '2', 0));
        $this->em->persist($source);
        $this->em->persist($derived);
        $this->em->flush();
        $this->em->clear();

        $this->client->request('GET', '/consumption?type=gas');
        self::assertSelectorTextContains('thead', 'Gazomierz');
        self::assertSelectorCount(2, 'thead th');
        self::assertSelectorTextNotContains('thead', 'Podwojona woda');

        $this->client->request('GET', '/consumption?type=water');
        self::assertSelectorTextContains('thead', 'Podwojona woda');
        self::assertSelectorTextNotContains('thead', 'Ukryty');
        self::assertSelectorTextContains('tbody', '10.000 m3');
    }

    public function testEmptyAccountAndUtilityWithNoHistory(): void
    {
        $this->client->request('GET', '/consumption');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('main nav');
        self::assertSelectorNotExists('table');

        $this->register('Lokal', UtilityType::Heat);
        $this->em->flush();
        $this->client->request('GET', '/consumption?type=unknown');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main [aria-current="page"]', 'Ciepło');
        self::assertSelectorNotExists('table');
    }

    private function register(string $name, UtilityType $type, string $owner = 'tomek'): MeterRegister
    {
        $meter = new Meter($owner, $name, $type);
        $meter->addRegister($register = new MeterRegister($meter, 'Główny', $type->defaultMeterUnit()));
        $this->em->persist($meter);

        return $register;
    }

    /** @param list<array{MeterRegister, string}> $values */
    private function session(string $name, string $date, array $values): void
    {
        $time = new \DateTimeImmutable($date.' 12:00');
        $session = new ReadingSession('tomek', $name, count($values));
        $session->closeComplete($time, $time);
        $this->em->persist($session);
        foreach ($values as [$register, $value]) {
            $reading = new MeterReading($register, $session, null, $time);
            $reading->confirm($value, 'tomek');
            $this->em->persist($reading);
        }
    }
}
