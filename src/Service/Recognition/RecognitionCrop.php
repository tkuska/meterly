<?php

declare(strict_types=1);

namespace App\Service\Recognition;

final readonly class RecognitionCrop
{
    public function __construct(
        public int $left,
        public int $top,
        public int $width,
        public int $height,
    ) {
    }
}
