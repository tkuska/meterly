<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Meter;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\ReadingSession;
use App\Enum\MeterRegisterKind;
use App\Enum\MeterUnit;
use App\Enum\UtilityType;
use App\Service\DecimalArithmetic;
use Doctrine\ORM\EntityManagerInterface;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use ZipArchive;

#[AsCommand(name: 'app:import-usage-workbook', description: 'Import meter readings from an XLSX workbook.')]
final class ImportUsageWorkbookCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DecimalArithmetic $decimalArithmetic,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'Path to the XLSX workbook.', 'Zużycie woda, prąd ciepło.xlsx')
            ->addOption('sheet', null, InputOption::VALUE_OPTIONAL, 'Sheet name to import.', 'Woda')
            ->addOption('owner', null, InputOption::VALUE_OPTIONAL, 'Owner login that should receive the imported data.', 'tomek')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, sprintf('Meter type (%s).', implode(', ', array_column(UtilityType::cases(), 'value'))), UtilityType::Water->value)
            ->addOption('unit', null, InputOption::VALUE_REQUIRED, sprintf('Register unit (%s). Defaults to the unit for the selected type.', implode(', ', array_column(MeterUnit::cases(), 'value'))));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = (string) $input->getArgument('path');
        $sheetName = (string) $input->getOption('sheet');
        $ownerId = (string) $input->getOption('owner');
        $type = UtilityType::tryFrom(strtolower((string) $input->getOption('type')));

        if ($type === null) {
            $output->writeln(sprintf('<error>Invalid --type. Use one of %s.</error>', implode(', ', array_column(UtilityType::cases(), 'value'))));

            return Command::INVALID;
        }

        $unitOption = $input->getOption('unit');
        $unit = $unitOption === null
            ? $type->defaultMeterUnit()
            : array_find(MeterUnit::cases(), static fn (MeterUnit $unit): bool => strcasecmp($unit->value, (string) $unitOption) === 0);

        if ($unit === null) {
            $output->writeln(sprintf('<error>Invalid --unit. Use one of %s.</error>', implode(', ', array_column(MeterUnit::cases(), 'value'))));

            return Command::INVALID;
        }

        if (!is_file($path)) {
            $output->writeln(sprintf('<error>Workbook not found: %s</error>', $path));

            return Command::FAILURE;
        }

        $workbook = $this->readWorkbook($path, $sheetName);
        $headers = $workbook['headers'];
        unset($headers[0]);
        $headers = array_filter($headers, static fn (string $value): bool => $value !== '');

        if ($headers === []) {
            $output->writeln('<error>No meter columns found in workbook.</error>');

            return Command::FAILURE;
        }

        foreach (array_count_values($headers) as $name => $count) {
            if ($count > 1) {
                $output->writeln(sprintf('<error>Meter column "%s" appears more than once in the sheet.</error>', OutputFormatter::escape((string) $name)));

                return Command::FAILURE;
            }
        }

        try {
            [$createdMeters, $createdSessions, $createdReadings] = $this->entityManager->wrapInTransaction(
                fn (): array => $this->importSheet($headers, $workbook['rows'], $ownerId, $sheetName, $type, $unit),
            );
        } catch (\InvalidArgumentException $exception) {
            $output->writeln('<error>'.OutputFormatter::escape($exception->getMessage()).'</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            'Imported %d meter(s), %d session(s), %d reading(s) from %s.',
            $createdMeters,
            $createdSessions,
            $createdReadings,
            basename($path),
        ));

        return Command::SUCCESS;
    }

    /**
     * @param array<int, string>             $headers
     * @param array<int, array<int, string>> $rows
     *
     * @return array{int, int, int}
     */
    private function importSheet(array $headers, array $rows, string $ownerId, string $sheetName, UtilityType $type, MeterUnit $unit): array
    {
        $registers = [];
        $createdMeters = 0;
        foreach ($headers as $column => $header) {
            $meterCreated = false;
            $meter = $this->ensureMeter($ownerId, $header, $type, $meterCreated);
            if ($meterCreated) {
                ++$createdMeters;
            }

            $registers[$column] = $this->ensurePrimaryRegister($meter, $unit);
        }

        $dates = [];
        $createdSessions = 0;
        $createdReadings = 0;

        foreach ($rows as $rowNumber => $row) {
            $dateSerial = $row[0] ?? '';
            if ($dateSerial === '') {
                continue;
            }

            if (!is_numeric($dateSerial) || !is_finite((float) $dateSerial)) {
                throw new \InvalidArgumentException(sprintf('Expected an Excel date in column A at row %d.', $rowNumber));
            }

            $day = $this->excelSerialToDateTimeImmutable($dateSerial);
            $date = $day->format('Y-m-d');
            if (isset($dates[$date])) {
                throw new \InvalidArgumentException(sprintf('Date %s appears more than once in the sheet (row %d).', $date, $rowNumber));
            }

            $dates[$date] = true;
            $sessionCreated = false;
            $session = $this->ensureSession($ownerId, $sheetName.' '.$date, count($registers), $day, $sessionCreated);
            if ($sessionCreated) {
                ++$createdSessions;
            }

            foreach ($registers as $column => $register) {
                $value = $row[$column] ?? '';

                if ($value === '') {
                    continue;
                }

                try {
                    if ($this->ensureReading($session, $register, $value, $day)) {
                        ++$createdReadings;
                    }
                } catch (\InvalidArgumentException $exception) {
                    throw new \InvalidArgumentException(sprintf('Invalid reading for meter "%s" at row %d.', $headers[$column], $rowNumber), previous: $exception);
                }
            }
        }

        return [$createdMeters, $createdSessions, $createdReadings];
    }

    private function ensureMeter(string $ownerId, string $name, UtilityType $type, ?bool &$created = null): Meter
    {
        $meter = $this->entityManager->getRepository(Meter::class)->findOneBy([
            'ownerId' => $ownerId,
            'name' => $name,
            'utilityType' => $type->value,
        ]);

        if (!$meter instanceof Meter) {
            $meter = new Meter($ownerId, $name, $type);
            $this->entityManager->persist($meter);
            $created = true;
        } else {
            $created = false;
        }

        return $meter;
    }

    private function ensurePrimaryRegister(Meter $meter, MeterUnit $unit): MeterRegister
    {
        $primaryRegister = null;
        foreach ($meter->getRegisters() as $register) {
            $primaryRegister ??= $register;
            if ($register->getName() === 'Główny') {
                $primaryRegister = $register;

                break;
            }
        }

        if ($primaryRegister !== null) {
            if ($primaryRegister->getUnit() !== $unit) {
                throw new \InvalidArgumentException(sprintf(
                    'Meter "%s" has primary register unit %s, but the import requires %s.',
                    $meter->getName(),
                    $primaryRegister->getUnit()->value,
                    $unit->value,
                ));
            }

            return $primaryRegister;
        }

        $register = new MeterRegister($meter, 'Główny', $unit, 3, MeterRegisterKind::General);
        $meter->addRegister($register);
        $this->entityManager->persist($register);

        return $register;
    }

    private function ensureSession(string $ownerId, string $name, int $expectedReadingCount, \DateTimeImmutable $day, ?bool &$created = null): ReadingSession
    {
        $session = $this->entityManager->getRepository(ReadingSession::class)->findOneBy([
            'ownerId' => $ownerId,
            'name' => $name,
        ]);

        if (!$session instanceof ReadingSession) {
            $session = new ReadingSession($ownerId, $name, $expectedReadingCount);
            $this->entityManager->persist($session);
            $created = true;
        } else {
            $session->setExpectedReadingCount($expectedReadingCount);
            $created = false;
        }

        $session->closeComplete($this->startOfDay($day), $this->endOfDay($day));

        return $session;
    }

    private function ensureReading(ReadingSession $session, MeterRegister $register, string $value, \DateTimeImmutable $day): bool
    {
        if ($session->getId() !== null && $register->getId() !== null) {
            $existing = $this->entityManager->getRepository(MeterReading::class)->findOneBy([
                'session' => $session,
                'register' => $register,
            ]);

            if ($existing instanceof MeterReading) {
                return false;
            }
        }

        $reading = new MeterReading($register, null, null, $day->setTime(12, 0));
        $reading->confirm($this->decimalArithmetic->normalize($value, $register->getScale()), $session->getOwnerId());
        $reading->assignSession($session);
        $this->entityManager->persist($reading);

        return true;
    }

    /**
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    private function readWorkbook(string $path, string $sheetName): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Unable to open workbook.');
        }

        try {
            $sheetPath = $this->sheetPathByName($zip, $sheetName);
            $sharedStrings = $this->sharedStrings($zip);
            $sheetXml = $zip->getFromName($sheetPath);

            if ($sheetXml === false) {
                throw new \RuntimeException(sprintf('Unable to read sheet: %s', $sheetName));
            }

            return $this->parseSheetRows($sheetXml, $sharedStrings);
        } finally {
            $zip->close();
        }
    }

    private function sheetPathByName(ZipArchive $zip, string $sheetName): string
    {
        $workbookXml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($workbookXml === false || $relsXml === false) {
            throw new \RuntimeException('Invalid workbook structure.');
        }

        $workbook = new DOMDocument();
        $workbook->loadXML($workbookXml, LIBXML_NONET);
        $workbookXpath = new DOMXPath($workbook);
        $workbookXpath->registerNamespace('a', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $workbookXpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

        $rels = new DOMDocument();
        $rels->loadXML($relsXml, LIBXML_NONET);
        $relsXpath = new DOMXPath($rels);
        $relsXpath->registerNamespace('pr', 'http://schemas.openxmlformats.org/package/2006/relationships');

        $sheetNode = $workbookXpath->query(sprintf('//a:sheets/a:sheet[@name="%s"]', $sheetName))->item(0);
        if (!$sheetNode instanceof DOMElement) {
            throw new \RuntimeException(sprintf('Sheet not found: %s', $sheetName));
        }

        $relationId = $sheetNode->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
        $relationNode = $relsXpath->query(sprintf('//pr:Relationship[@Id="%s"]', $relationId))->item(0);
        if (!$relationNode instanceof DOMElement) {
            throw new \RuntimeException(sprintf('Workbook relation not found for sheet: %s', $sheetName));
        }

        return 'xl/'.ltrim($relationNode->getAttribute('Target'), '/');
    }

    /**
     * @return list<string>
     */
    private function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }

        $document = new DOMDocument();
        $document->loadXML($xml, LIBXML_NONET);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $values = [];
        foreach ($xpath->query('//a:si') as $item) {
            $values[] = trim($item instanceof DOMElement ? $item->textContent : '');
        }

        return $values;
    }

    /**
     * @param list<string> $sharedStrings
     *
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    private function parseSheetRows(string $sheetXml, array $sharedStrings): array
    {
        $document = new DOMDocument();
        $document->loadXML($sheetXml, LIBXML_NONET);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        $rows = [];
        foreach ($xpath->query('//a:sheetData/a:row') as $rowNode) {
            if (!$rowNode instanceof DOMElement) {
                continue;
            }

            $rowIndex = (int) $rowNode->getAttribute('r');
            $values = [];

            foreach ($xpath->query('a:c', $rowNode) as $cellNode) {
                if (!$cellNode instanceof DOMElement) {
                    continue;
                }

                $reference = $cellNode->getAttribute('r');
                $columnIndex = $this->columnIndexFromReference($reference);
                $values[$columnIndex] = $this->cellValue($cellNode, $sharedStrings);
            }

            ksort($values);
            $rows[$rowIndex] = $values;
        }

        ksort($rows);

        return [
            'headers' => reset($rows) ?: [],
            'rows' => array_slice($rows, 1, preserve_keys: true),
        ];
    }

    /**
     * @param list<string> $sharedStrings
     */
    private function cellValue(DOMElement $cell, array $sharedStrings): string
    {
        $type = $cell->getAttribute('t');
        if ($type === 'inlineStr') {
            return trim($cell->textContent);
        }

        $valueNode = $cell->getElementsByTagName('v')->item(0);
        if (!$valueNode instanceof DOMElement) {
            return '';
        }

        $value = trim($valueNode->textContent);

        if ($type === 's' && isset($sharedStrings[(int) $value])) {
            return $sharedStrings[(int) $value];
        }

        return $value;
    }

    private function columnIndexFromReference(string $reference): int
    {
        preg_match('/^([A-Z]+)/', $reference, $matches);
        $letters = $matches[1] ?? 'A';
        $index = 0;

        foreach (str_split($letters) as $letter) {
            $index = ($index * 26) + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private function excelSerialToDateTimeImmutable(string $serial): \DateTimeImmutable
    {
        $days = (float) $serial;
        $base = new \DateTimeImmutable('1899-12-30 00:00:00');
        $wholeDays = (int) floor($days);
        $fraction = $days - $wholeDays;
        $seconds = (int) round($fraction * 86400);

        return $base->modify(sprintf('+%d days +%d seconds', $wholeDays, $seconds));
    }

    private function startOfDay(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return $date->setTime(0, 0);
    }

    private function endOfDay(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return $date->setTime(23, 59, 59);
    }
}
