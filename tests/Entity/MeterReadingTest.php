<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Meter;
use App\Entity\MeterPhoto;
use App\Entity\MeterReading;
use App\Entity\MeterRegister;
use App\Entity\RecognitionAttempt;
use App\Entity\RecognitionCandidate;
use App\Enum\MeterUnit;
use App\Enum\MeterReadingStatus;
use App\Enum\UtilityType;
use PHPUnit\Framework\TestCase;

final class MeterReadingTest extends TestCase
{
    public function testConfirmingRecognizedValueKeepsMachineResultAuditable(): void
    {
        $register = new MeterRegister(new Meter('user-1', 'Main water', UtilityType::Water), 'Main', MeterUnit::CubicMeter);
        $photo = new MeterPhoto('user-1', $register, null, 'meter-photos/photo.jpg', 'image/jpeg', 12345, str_repeat('a', 64));
        $attempt = new RecognitionAttempt($photo);
        $candidate = new RecognitionCandidate($attempt, '00123,450', '123.450000', '0.9100', 1);
        $reading = new MeterReading($register, null, $photo, new \DateTimeImmutable('2026-07-11 10:00:00'));

        $reading->setRecognitionCandidate($candidate);
        $reading->confirm('123.450000', 'user-1');

        self::assertSame(MeterReadingStatus::Confirmed, $reading->getStatus());
        self::assertSame('123.450000', $reading->getRecognizedValue());
        self::assertSame('0.9100', $reading->getRecognizedConfidence());
        self::assertSame('123.450000', $reading->getConfirmedValue());
        self::assertFalse($reading->wasCorrected());
    }

    public function testManualCorrectionDoesNotOverwriteRecognizedValue(): void
    {
        $register = new MeterRegister(new Meter('user-1', 'Main water', UtilityType::Water), 'Main', MeterUnit::CubicMeter);
        $photo = new MeterPhoto('user-1', $register, null, 'meter-photos/photo.jpg', 'image/jpeg', 12345, str_repeat('a', 64));
        $attempt = new RecognitionAttempt($photo);
        $candidate = new RecognitionCandidate($attempt, '128.000', '128.000000', '0.6200', 1);
        $reading = new MeterReading($register, null, $photo, new \DateTimeImmutable('2026-07-11 10:00:00'));

        $reading->setRecognitionCandidate($candidate);
        $reading->confirm('123.000000', 'user-1');

        self::assertSame('128.000000', $reading->getRecognizedValue());
        self::assertSame('123.000000', $reading->getConfirmedValue());
        self::assertTrue($reading->wasCorrected());
    }

    public function testManualReadingCanBeConfirmedWithoutRecognitionCandidate(): void
    {
        $register = new MeterRegister(new Meter('user-1', 'Main water', UtilityType::Water), 'Main', MeterUnit::CubicMeter);
        $reading = new MeterReading($register, null, null, new \DateTimeImmutable('2026-07-11 10:00:00'));

        $reading->confirm('88.125000', 'user-1');

        self::assertSame(MeterReadingStatus::Confirmed, $reading->getStatus());
        self::assertNull($reading->getRecognizedValue());
        self::assertSame('88.125000', $reading->getConfirmedValue());
        self::assertFalse($reading->wasCorrected());
        self::assertSame('user-1', $reading->getConfirmedById());
        self::assertInstanceOf(\DateTimeImmutable::class, $reading->getConfirmedAt());
    }

    public function testConfirmedReadingCanBeUpdatedWithoutLosingRecognizedValue(): void
    {
        $register = new MeterRegister(new Meter('user-1', 'Main water', UtilityType::Water), 'Main', MeterUnit::CubicMeter);
        $photo = new MeterPhoto('user-1', $register, null, 'meter-photos/photo.jpg', 'image/jpeg', 12345, str_repeat('a', 64));
        $attempt = new RecognitionAttempt($photo);
        $candidate = new RecognitionCandidate($attempt, '128.000', '128.000000', '0.6200', 1);
        $reading = new MeterReading($register, null, $photo, new \DateTimeImmutable('2026-07-11 10:00:00'));

        $reading->setRecognitionCandidate($candidate);
        $reading->confirm('128.000000', 'user-1');
        $reading->updateConfirmedReading('127.500000', new \DateTimeImmutable('2026-07-11 11:30:00'), 'user-2');

        self::assertSame(MeterReadingStatus::Confirmed, $reading->getStatus());
        self::assertSame('128.000000', $reading->getRecognizedValue());
        self::assertSame('127.500000', $reading->getConfirmedValue());
        self::assertSame('2026-07-11 11:30', $reading->getMeasuredAt()->format('Y-m-d H:i'));
        self::assertSame('user-2', $reading->getConfirmedById());
        self::assertTrue($reading->wasCorrected());
    }

}
