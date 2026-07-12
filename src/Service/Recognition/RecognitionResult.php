<?php

declare(strict_types=1);

namespace App\Service\Recognition;

final readonly class RecognitionResult
{
    /**
     * @param list<RecognitionCandidateData> $candidates
     * @param list<string>                   $warnings
     * @param array<string, mixed>|null      $rawResult
     */
    public function __construct(
        public string $provider,
        public ?string $modelName,
        public ?string $modelVersion,
        public array $candidates,
        public array $warnings = [],
        public ?array $rawResult = null,
    ) {
    }
}
