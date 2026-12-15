<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 041 · FR-018 — «اللينك مش شغال», one per reader per link while open.
 *
 * Kind (أ): the reporter's own row. ⚠️ NO `uuid` (A8): it is written with
 * `insertOrIgnore`, which boots no model, so `HasUuid` would never fire — and on
 * MySQL a NOT NULL uuid would be stored as `''` and collide every later report
 * (`database.md`). Nothing addresses a report from outside anyway.
 *
 * ⚠️ THE DEDUPE IS `open_key`. It is `1` while the report is open and NULL once
 * resolved; NULL never equals NULL in a unique index, so one OPEN report per
 * reader per link is enforced by the engine and any number of resolved ones
 * stay beside it — a reader may report the same link again after it was fixed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_link_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_link_id')->constrained('school_links')->cascadeOnDelete();
            $table->foreignId('reporter_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('open_key')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by_user_id')->nullable();
            $table->timestamps();

            // Hand-named: the generated name is 67 characters, and MySQL refuses
            // any identifier past 64 (`database.md`, last entry).
            $table->unique(
                ['school_link_id', 'reporter_user_id', 'open_key'],
                'school_link_reports_open_unique',
            );
            // The reporter's own rows (export, erasure) — the unique above leads
            // with the link, so it cannot answer that.
            $table->index('reporter_user_id', 'school_link_reports_reporter_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_link_reports');
    }
};
