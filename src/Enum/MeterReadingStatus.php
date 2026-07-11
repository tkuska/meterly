<?php

declare(strict_types=1);

namespace App\Enum;

enum MeterReadingStatus: string
{
    case NeedsReview = 'needs_review';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
}
