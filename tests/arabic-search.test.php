<?php
declare(strict_types=1);

require __DIR__ . '/../includes/arabic_search.php';

$cases = [
    ["اسراء  احمد محمد", "اسراء احمد محمد"],
    ["اسراء\u{00A0}احمد محمد", "اسراء احمد محمد"],
    ["إسراء احمد محمد", "اسراء احمد محمد"],
    ["آلاء أحمد", "الاء احمد"],
    ["  اسراء   احمد   محمد  ", "اسراء احمد محمد"],
];

foreach ($cases as [$input, $expected]) {
    $actual = mde_normalize_arabic_search($input);
    if ($actual !== $expected) {
        throw new RuntimeException("Arabic search normalization failed: " . json_encode([$input, $expected, $actual], JSON_UNESCAPED_UNICODE));
    }
}

echo "Arabic search normalization tests passed.\n";
