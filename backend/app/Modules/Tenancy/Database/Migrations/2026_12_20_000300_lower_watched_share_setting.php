<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
| Spec 042 — a recording counts as watched at 25%, not half.
|
| The stored row beats the config default, and the seeder writes every key in
| production, so changing the default alone would change nothing there. Only the
| OLD DEFAULT is moved: a number somebody chose stays theirs.
|
| Decoded here rather than compared in SQL: MySQL normalises a JSON document and
| SQLite stores the text it was given.
*/
return new class extends Migration
{
    private const KEY = 'media.watched_share';

    public function up(): void
    {
        $stored = DB::table('platform_settings')->where('key', self::KEY)->value('value');

        if (is_string($stored) && is_numeric($old = json_decode($stored, true)) && (float) $old === 0.5) {
            DB::table('platform_settings')->where('key', self::KEY)->update(['value' => json_encode(0.25)]);
        }

        Cache::forget('platform_settings:'.self::KEY);
    }

    public function down(): void {}
};
