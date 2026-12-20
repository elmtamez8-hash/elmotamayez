<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Enums;

/**
 * Where a mark came from.
 *
 * The spec forbids manual entry as the *primary* source (FR-022), so this is not
 * a preference — it is the field that makes SC-004 checkable: zero rows whose
 * primary source is a person.
 */
enum AttendanceSource: string
{
    case Automatic = 'automatic';
    case Manual = 'manual';
    /** Absent, then played enough of the session's recording (spec 042). */
    case Recording = 'recording';
    /** Absent, then downloaded the session's file (spec 042). */
    case File = 'file';

    public function label(): string
    {
        return match ($this) {
            self::Automatic => 'آلي',
            self::Manual => 'تحضير يدوي',
            self::Recording => 'شاهد التسجيل',
            self::File => 'نزّل ملف الحصة',
        };
    }

    public function isMadeUp(): bool
    {
        return ! in_array($this->value, self::inPersonValues(), true);
    }

    /**
     * The sources that say «was in the room».
     *
     * ⛔ AN ALLOW-LIST, NEVER A DENY-LIST (027 · FR-048ج): points, the teacher's
     * public numbers, who may rate them and what content is open all read this,
     * and a source added tomorrow must earn nothing until it is named here.
     *
     * @return list<string>
     */
    public static function inPersonValues(): array
    {
        return [self::Automatic->value, self::Manual->value];
    }
}
