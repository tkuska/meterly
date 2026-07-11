<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\DecimalArithmetic;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class DecimalExtension extends AbstractExtension
{
    public function __construct(private readonly DecimalArithmetic $decimalArithmetic)
    {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('format_decimal', $this->formatDecimal(...)),
        ];
    }

    public function formatDecimal(?string $value, int $scale = 6): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        return $this->decimalArithmetic->normalize($value, $scale);
    }
}
