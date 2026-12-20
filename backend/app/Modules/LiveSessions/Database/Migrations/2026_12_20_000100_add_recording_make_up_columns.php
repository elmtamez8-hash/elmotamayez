<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Spec 042 — making up a missed session from its recording or its file.
|
| `attendances.made_up_at` is WHEN; `attendances.source` (varchar 16, already
| there) says HOW. `class_sessions.recording_published_at` is the FIRST time the
| recording reached the course tree, and the seven days count from it: a
| re-published recording must not start them again.
|
| No backfill. A recording published before this has no stamp, and its window
| falls back to the session's end.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table): void {
            $table->timestamp('made_up_at')->nullable();
        });

        Schema::table('class_sessions', function (Blueprint $table): void {
            $table->timestamp('recording_published_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table): void {
            $table->dropColumn('made_up_at');
        });

        Schema::table('class_sessions', function (Blueprint $table): void {
            $table->dropColumn('recording_published_at');
        });
    }
};
