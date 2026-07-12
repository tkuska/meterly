<?php

declare(strict_types=1);

namespace App\Service\Recognition;

final readonly class RecognitionCandidateData
{
    public function __construct(
        public string $rawValue,
        public string $normalizedValue,
        public ?string $confidence,
    ) {
    }
}
