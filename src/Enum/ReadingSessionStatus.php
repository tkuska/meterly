<?php

declare(strict_types=1);

namespace App\Enum;

enum ReadingSessionStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Incomplete = 'incomplete';
}
