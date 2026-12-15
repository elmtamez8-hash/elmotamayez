<?php

declare(strict_types=1);

use App\Modules\Schools\Support\SchoolNameNormalizer;

/*
| Spec 041 · R7/A7 — the grouping key of the suggestion review.
|
| The independent test of US3 is three students typing one school three ways and
| the admin seeing ONE group. That is this function, and nothing else decides it.
*/

it('folds the three spellings of one school into one key', function (): void {
    $keys = array_map(
        SchoolNameNormalizer::normalize(...),
        ['مدرسة الوكرة', 'مدرسه الوكره', 'الوكرة'],
    );

    expect(array_unique($keys))->toBe(['الوكره']);
});

it('drops diacritics and the tatweel', function (): void {
    expect(SchoolNameNormalizer::normalize('مَدْرَسَةُ الوَكْـرَة'))->toBe('الوكره');
});

it('unifies the alef forms, the ta marbuta and the alef maqsura', function (): void {
    expect(SchoolNameNormalizer::normalize('أبو بكر'))->toBe('ابو بكر')
        ->and(SchoolNameNormalizer::normalize('إبن الهيثم'))->toBe('ابن الهيثم')
        ->and(SchoolNameNormalizer::normalize('آمنة'))->toBe('امنه')
        ->and(SchoolNameNormalizer::normalize('مصطفى'))->toBe('مصطفي');
});

it('collapses whitespace and folds Latin case', function (): void {
    expect(SchoolNameNormalizer::normalize("  مدرسة   Al   Wakra\t "))->toBe('al wakra');
});

it('strips the stage words from the end, however many', function (): void {
    expect(SchoolNameNormalizer::normalize('مدرسة الشحانية الإعدادية الثانوية'))->toBe('الشحانيه')
        ->and(SchoolNameNormalizer::normalize('الزبير الابتدائية'))->toBe('الزبير');
});

it('keeps a boys school and a girls school apart', function (): void {
    expect(SchoolNameNormalizer::normalize('الأندلس بنين'))
        ->not->toBe(SchoolNameNormalizer::normalize('الأندلس بنات'));
});

it('never strips a name down to nothing', function (): void {
    // A student who typed only «مدرسة» or only «الثانوية» still groups on what
    // they wrote, rather than on an empty key every such row would share.
    expect(SchoolNameNormalizer::normalize('مدرسة'))->toBe('مدرسه')
        ->and(SchoolNameNormalizer::normalize('الثانوية'))->toBe('الثانويه')
        ->and(SchoolNameNormalizer::normalize('   '))->toBe('');
});
