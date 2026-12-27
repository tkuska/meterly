<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Enum\MeterReadingStatus;
use App\Enum\MeterUnit;
use App\Enum\UtilityType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use ZipArchive;

final class ImportUsageWorkbookCommandTest extends KernelTestCase
{
    private const OWNER = 'workbook-import-test';
    private const ROWS = <<<'XML'
        <row r="1">
            <c r="A1" t="inlineStr"><is><t>Date</t></is></c>
            <c r="D1" t="inlineStr"><is><t>Workshop meter</t></is></c>
        </row>
        <row r="2">
            <c r="A2"><v>46000</v></c>
            <c r="B2"><v>10</v></c>
            <c r="D2"><v>42.125</v></c>
        </row>
        XML;

    private EntityManagerInterface $entityManager;
    private string $workbookPath;

    protected function setUp(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('XLSX import requires the ZIP extension.');
        }

        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->getConnection()->rollBack();
        }

        if (isset($this->workbookPath)) {
            unlink($this->workbookPath);
        }

        parent::tearDown();
    }

    /** @param array<string, string> $options */
    #[DataProvider('importOptions')]
    public function testImportsSelectedTypeAndUnit(array $options, UtilityType $expectedType, MeterUnit $expectedUnit): void
    {
        $otherType = $expectedType === UtilityType::Water ? UtilityType::Heat : UtilityType::Water;
        $this->seedMeter($otherType, $otherType->defaultMeterUnit());

        $input = $this->createWorkbook(self::ROWS) + $options;
        $tester = $this->commandTester();
        self::assertSame(Command::SUCCESS, $tester->execute($input), $tester->getDisplay());
        self::assertStringContainsString('Imported 1 meter(s), 1 session(s), 1 reading(s)', $tester->getDisplay());
        $this->entityManager->clear();

        $meter = $this->entityManager->getRepository(Meter::class)->findOneBy([
            'ownerId' => self::OWNER,
            'name' => 'Workshop meter',
            'utilityType' => $expectedType->value,
        ]);
        self::assertInstanceOf(Meter::class, $meter);
        $register = $meter->getRegisters()->first();
        self::assertInstanceOf(MeterRegister::class, $register);
        self::assertSame($expectedUnit, $register->getUnit());
        $reading = $this->entityManager->getRepository(MeterReading::class)->findOneBy(['register' => $register]);
        self::assertInstanceOf(MeterReading::class, $reading);
        self::assertSame(MeterReadingStatus::Confirmed, $reading->getStatus());
        self::assertSame('42.125000', $reading->getConfirmedValue());

        self::assertSame(Command::SUCCESS, $tester->execute($input), $tester->getDisplay());
        self::assertStringContainsString('Imported 0 meter(s), 0 session(s), 0 reading(s)', $tester->getDisplay());
    }

    public static function importOptions(): iterable
    {
        yield 'default water' => [[], UtilityType::Water, MeterUnit::CubicMeter];
        yield 'electricity with its default unit' => [['--type' => 'electricity'], UtilityType::Electricity, MeterUnit::KilowattHour];
        yield 'heat with GJ' => [['--type' => 'heat', '--unit' => 'GJ'], UtilityType::Heat, MeterUnit::Gigajoule];
        yield 'heat with an explicit unit override' => [['--type' => 'heat', '--unit' => 'kWh'], UtilityType::Heat, MeterUnit::KilowattHour];
    }

    #[DataProvider('invalidOptions')]
    public function testRejectsInvalidOption(string $option): void
    {
        $tester = $this->commandTester();

        self::assertSame(Command::INVALID, $tester->execute([$option => 'invalid']));
        self::assertStringContainsString('Invalid '.$option, $tester->getDisplay());
    }

    public static function invalidOptions(): iterable
    {
        yield ['--type'];
        yield ['--unit'];
    }

    public function testRejectsDifferentUnitOnExistingRegister(): void
    {
        $meter = $this->seedMeter(UtilityType::Heat, MeterUnit::KilowattHour);
        $tester = $this->commandTester();

        self::assertSame(Command::FAILURE, $tester->execute($this->createWorkbook(self::ROWS) + ['--type' => 'heat']));
        self::assertStringContainsString('primary register unit kWh, but the import requires Gj', $tester->getDisplay());
        self::assertSame('kWh', $this->entityManager->getConnection()->fetchOne(
            'SELECT unit FROM meter_register WHERE meter_id = ?',
            [$meter->getId()],
        ));
    }

    public function testInvalidDatePreventsPartialImport(): void
    {
        $tester = $this->commandTester();
        $invalidRow = '<row r="5"><c r="A5" t="inlineStr"><is><t>2026-04-31</t></is></c><c r="D5"><v>45.200</v></c></row>';

        self::assertSame(Command::FAILURE, $tester->execute($this->createWorkbook(self::ROWS.$invalidRow) + ['--type' => 'electricity']));
        self::assertStringContainsString('Expected an Excel date in column A at row 5', $tester->getDisplay());
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM meter WHERE owner_id = ?',
            [self::OWNER],
        ));
    }

    private function seedMeter(UtilityType $type, MeterUnit $unit): Meter
    {
        $meter = new Meter(self::OWNER, 'Workshop meter', $type);
        $meter->addRegister(new MeterRegister($meter, 'Główny', $unit));
        $this->entityManager->persist($meter);
        $this->entityManager->flush();

        return $meter;
    }

    private function commandTester(): CommandTester
    {
        $application = new Application(self::$kernel);

        return new CommandTester($application->find('app:import-usage-workbook'));
    }

    /** @return array<string, string> */
    private function createWorkbook(string $rows): array
    {
        $path = tempnam(sys_get_temp_dir(), 'meterly-workbook-');
        self::assertIsString($path);
        $this->workbookPath = $path;

        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
        $zip->addFromString('xl/workbook.xml', <<<'XML'
            <workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"
                      xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
                <sheets><sheet name="Usage" r:id="rId1"/></sheets>
            </workbook>
            XML);
        $zip->addFromString('xl/_rels/workbook.xml.rels', <<<'XML'
            <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                <Relationship Id="rId1" Target="worksheets/sheet1.xml"/>
            </Relationships>
            XML);
        $zip->addFromString('xl/worksheets/sheet1.xml', sprintf(
            '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>%s</sheetData></worksheet>',
            $rows,
        ));
        self::assertTrue($zip->close());

        return ['path' => $path, '--owner' => self::OWNER, '--sheet' => 'Usage'];
    }
}
