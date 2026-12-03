<?php

namespace App\Services\PlatformEngagement\Reports;

final class Format
{
    /** 18420 → "18,420"; decimals only when the value has them. */
    public static function number(int|float|string|null $value): string
    {
        $value = (float) $value;

        return number_format($value, floor($value) == $value ? 0 : 2);
    }
}
