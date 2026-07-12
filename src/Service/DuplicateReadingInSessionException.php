<?php

declare(strict_types=1);

namespace App\Service;

final class DuplicateReadingInSessionException extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Dla tego rejestru w tej sesji istnieje już odczyt.');
    }
}
