<?php

declare(strict_types=1);

namespace App\Service\Recognition;

interface MeterReadingRecognizerInterface
{
    public function recognize(string $imagePath, string $mimeType, ?RecognitionCrop $crop = null): RecognitionResult;
}
