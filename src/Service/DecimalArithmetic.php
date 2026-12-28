<?php

declare(strict_types=1);

namespace App\Service;

final class DecimalArithmetic
{
    public function normalize(string $value, int $scale = 6): string
    {
        $value = str_replace(',', '.', trim($value));

        if (!preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            throw new \InvalidArgumentException('Invalid decimal value.');
        }

        $negative = str_starts_with($value, '-');
        $unsigned = $negative ? substr($value, 1) : $value;
        [$integer, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        if ($scale === 0) {
            return $negative && $integer !== '0' ? '-'.$integer : $integer;
        }

        $fraction = substr(str_pad($fraction, $scale, '0'), 0, $scale);
        $normalized = $integer.'.'.$fraction;

        return $negative && $normalized !== '0.'.str_repeat('0', $scale) ? '-'.$normalized : $normalized;
    }

    public function subtract(string $left, string $right, int $scale = 6): string
    {
        return $this->fromScaledString($this->addScaledStrings($this->toScaledString($left, $scale), $this->negateScaledString($this->toScaledString($right, $scale))), $scale);
    }

    public function multiply(string $left, string $right, int $scale = 6): string
    {
        $leftScaled = $this->toScaledString($left, $scale);
        $rightScaled = $this->toScaledString($right, $scale);
        $negative = str_starts_with($leftScaled, '-') !== str_starts_with($rightScaled, '-');
        $product = $this->multiplyAbs(
            str_starts_with($leftScaled, '-') ? substr($leftScaled, 1) : $leftScaled,
            str_starts_with($rightScaled, '-') ? substr($rightScaled, 1) : $rightScaled,
        );
        $product = $this->truncateScaledProduct($product, $scale);

        if ($product === '0') {
            return $this->fromScaledString('0', $scale);
        }

        return $this->fromScaledString($negative ? '-'.$product : $product, $scale);
    }

    /**
     * @param list<string> $values
     */
    public function sum(array $values, int $scale = 6): string
    {
        $sum = '0';

        foreach ($values as $value) {
            $sum = $this->addScaledStrings($sum, $this->toScaledString($value, $scale));
        }

        return $this->fromScaledString($sum, $scale);
    }

    public function compare(string $left, string $right, int $scale = 6): int
    {
        return $this->compareScaledStrings($this->toScaledString($left, $scale), $this->toScaledString($right, $scale));
    }

    private function toScaledString(string $value, int $scale): string
    {
        $normalized = $this->normalize($value, $scale);
        $negative = str_starts_with($normalized, '-');
        $unsigned = $negative ? substr($normalized, 1) : $normalized;
        $scaled = ltrim(str_replace('.', '', $unsigned), '0');
        $scaled = $scaled === '' ? '0' : $scaled;

        return $negative && $scaled !== '0' ? '-'.$scaled : $scaled;
    }

    private function fromScaledString(string $value, int $scale): string
    {
        $negative = str_starts_with($value, '-');
        $absolute = $negative ? substr($value, 1) : $value;
        $absolute = ltrim($absolute, '0');
        $absolute = $absolute === '' ? '0' : $absolute;
        if ($scale === 0) {
            return $negative && $absolute !== '0' ? '-'.$absolute : $absolute;
        }

        $padded = str_pad($absolute, $scale + 1, '0', STR_PAD_LEFT);
        $integer = substr($padded, 0, -$scale);
        $fraction = substr($padded, -$scale);
        $decimal = ltrim($integer, '0');
        $decimal = ($decimal === '' ? '0' : $decimal).'.'.$fraction;

        return $negative && $absolute !== '0' ? '-'.$decimal : $decimal;
    }

    private function negateScaledString(string $value): string
    {
        if ($value === '0') {
            return $value;
        }

        return str_starts_with($value, '-') ? substr($value, 1) : '-'.$value;
    }

    private function addScaledStrings(string $left, string $right): string
    {
        $leftNegative = str_starts_with($left, '-');
        $rightNegative = str_starts_with($right, '-');
        $leftAbs = $leftNegative ? substr($left, 1) : $left;
        $rightAbs = $rightNegative ? substr($right, 1) : $right;

        if ($leftNegative === $rightNegative) {
            $sum = $this->addAbs($leftAbs, $rightAbs);

            return $leftNegative && $sum !== '0' ? '-'.$sum : $sum;
        }

        $compare = $this->compareAbs($leftAbs, $rightAbs);

        if ($compare === 0) {
            return '0';
        }

        if ($compare > 0) {
            $diff = $this->subtractAbs($leftAbs, $rightAbs);

            return $leftNegative ? '-'.$diff : $diff;
        }

        $diff = $this->subtractAbs($rightAbs, $leftAbs);

        return $rightNegative ? '-'.$diff : $diff;
    }

    private function compareScaledStrings(string $left, string $right): int
    {
        $leftNegative = str_starts_with($left, '-');
        $rightNegative = str_starts_with($right, '-');

        if ($leftNegative && !$rightNegative) {
            return -1;
        }

        if (!$leftNegative && $rightNegative) {
            return 1;
        }

        $compare = $this->compareAbs($leftNegative ? substr($left, 1) : $left, $rightNegative ? substr($right, 1) : $right);

        return $leftNegative ? -$compare : $compare;
    }

    private function compareAbs(string $left, string $right): int
    {
        $left = ltrim($left, '0') ?: '0';
        $right = ltrim($right, '0') ?: '0';

        if (strlen($left) !== strlen($right)) {
            return strlen($left) <=> strlen($right);
        }

        return $left <=> $right;
    }

    private function addAbs(string $left, string $right): string
    {
        $left = strrev($left);
        $right = strrev($right);
        $max = max(strlen($left), strlen($right));
        $carry = 0;
        $result = '';

        for ($i = 0; $i < $max; ++$i) {
            $sum = (int) ($left[$i] ?? '0') + (int) ($right[$i] ?? '0') + $carry;
            $result .= (string) ($sum % 10);
            $carry = intdiv($sum, 10);
        }

        if ($carry > 0) {
            $result .= (string) $carry;
        }

        return ltrim(strrev($result), '0') ?: '0';
    }

    private function subtractAbs(string $left, string $right): string
    {
        $left = strrev($left);
        $right = strrev($right);
        $borrow = 0;
        $result = '';

        for ($i = 0, $max = strlen($left); $i < $max; ++$i) {
            $digit = (int) $left[$i] - $borrow;
            $subtrahend = (int) ($right[$i] ?? '0');

            if ($digit < $subtrahend) {
                $digit += 10;
                $borrow = 1;
            } else {
                $borrow = 0;
            }

            $result .= (string) ($digit - $subtrahend);
        }

        return ltrim(strrev($result), '0') ?: '0';
    }

    private function multiplyAbs(string $left, string $right): string
    {
        $leftDigits = array_reverse(str_split(ltrim($left, '0') ?: '0'));
        $rightDigits = array_reverse(str_split(ltrim($right, '0') ?: '0'));
        $result = array_fill(0, count($leftDigits) + count($rightDigits), 0);

        foreach ($leftDigits as $i => $leftDigit) {
            foreach ($rightDigits as $j => $rightDigit) {
                $result[$i + $j] += (int) $leftDigit * (int) $rightDigit;
            }
        }

        $carry = 0;
        foreach ($result as $index => $value) {
            $value += $carry;
            $result[$index] = $value % 10;
            $carry = intdiv($value, 10);
        }

        while ($carry > 0) {
            $result[] = $carry % 10;
            $carry = intdiv($carry, 10);
        }

        return ltrim(implode('', array_reverse(array_map('strval', $result))), '0') ?: '0';
    }

    private function truncateScaledProduct(string $value, int $scale): string
    {
        if ($scale <= 0) {
            return ltrim($value, '0') ?: '0';
        }

        if (strlen($value) <= $scale) {
            return '0';
        }

        return ltrim(substr($value, 0, -$scale), '0') ?: '0';
    }
}
