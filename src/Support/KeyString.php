<?php

declare(strict_types=1);

namespace RoundlyConsulting\Advertisements\Support;

/**
 * Whether a string reference is shaped like a bigint primary key — digits only, short
 * enough for a signed 64-bit integer, in canonical form (no leading zero) — so a resolver
 * may try it as an id. `"05"` never aliases row 5: one row answers to one spelling.
 *
 * @internal
 */
final class KeyString
{
    public static function isKey(string $value): bool
    {
        return $value !== '' && ctype_digit($value) && strlen($value) <= 18
            && ($value === '0' || $value[0] !== '0');
    }
}
