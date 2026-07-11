<?php

declare(strict_types=1);

namespace App\Enum;

enum RecognitionAttemptStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
