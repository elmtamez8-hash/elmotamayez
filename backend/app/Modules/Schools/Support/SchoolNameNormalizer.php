<?php

declare(strict_types=1);

namespace App\Modules\Schools\Support;

/**
 * What three spellings of one school have in common (spec 041 · R7, A7).
 *
 * «مدرسة الوكرة», «مدرسه الوكره» and «الوكرة» are one school typed three ways,
 * and the review screen groups suggestions on this value so the admin decides
 * them once. It is a grouping key, never a display name: the student's own
 * spelling is stored beside it and shown.
 *
 * The steps, in order:
 *  1. diacritics and the tatweel go (a vowelled «مَدْرَسَة» is the same word);
 *  2. أ إ آ ٱ → ا, ة → ه, ى → ي — the three letters Arabic keyboards and habits
 *     disagree on most;
 *  3. whitespace collapses, Latin letters fold to lower case;
 *  4. a leading «مدرسة» and trailing stage words go — «الوكرة الإعدادية» and
 *     «الوكرة» are one school seen from two stages, and the stage is grouped on
 *     separately (`stage_slug`).
 *
 * Pure, static and stateless: the same input gives the same key on every
 * engine, which is what a stored grouping column needs.
 */
final class SchoolNameNormalizer
{
    /** Normalised forms of the words stripped from the front. */
    private const LEADING = ['مدرسه'];

    /**
     * Normalised forms of the words stripped from the end, repeatedly.
     *
     * ⚠️ «بنين» / «بنات» ARE NOT HERE, ON PURPOSE: «الأندلس بنين» and «الأندلس
     * بنات» are two schools, and stripping the word would group a boys' school's
     * students into a girls' school.
     */
    private const TRAILING = [
        'الابتدائيه',
        'ابتدائيه',
        'الاعداديه',
        'اعداديه',
        'الثانويه',
        'ثانويه',
    ];

    public static function normalize(string $name): string
    {
        // 1. Harakat (U+064B–U+065F), the superscript alef (U+0670) and the
        //    tatweel (U+0640).
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $name);

        // 2. The letters people disagree on.
        $text = strtr($text, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
        ]);

        // 3. Whitespace (any Unicode space) and case.
        $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));

        // 4. The words that describe the school rather than name it.
        $words = $text === '' ? [] : explode(' ', $text);

        while (count($words) > 1 && in_array($words[0], self::LEADING, true)) {
            array_shift($words);
        }

        while (count($words) > 1 && in_array($words[count($words) - 1], self::TRAILING, true)) {
            array_pop($words);
        }

        return implode(' ', $words);
    }
}
