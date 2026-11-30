<?php
declare(strict_types=1);

/**
 * Normalize user-entered Arabic search text without changing stored names.
 * Handles repeated/invisible whitespace and common Alef variants.
 */
function mde_normalize_arabic_search(string $value): string
{
    $value = str_replace(
        ["\u{200B}", "\u{200C}", "\u{200D}", "\u{200E}", "\u{200F}", "\u{2060}", "\u{FEFF}"],
        '',
        $value
    );
    $value = preg_replace('/[\p{Z}\s]+/u', ' ', $value) ?? $value;
    $value = trim($value);
    $value = preg_replace('/[أإآٱ]/u', 'ا', $value) ?? $value;

    return $value;
}
