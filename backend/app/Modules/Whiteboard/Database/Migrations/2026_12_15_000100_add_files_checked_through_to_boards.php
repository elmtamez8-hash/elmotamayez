<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `PruneBoardFilesJob` reads every page scene of an idle board to find the files
 * nothing names — and an idle board stays idle, so it was read again every night
 * with nothing changed. This is the age cutoff its last look used: every ready
 * file created before it was checked against the pages as they then stood.
 * NULL means «look again» — never looked, or a page reference may have dropped
 * since (`SaveBoardScene` and `DeleteBoardPage` clear it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boards', function (Blueprint $table): void {
            $table->timestamp('files_checked_through')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boards', function (Blueprint $table): void {
            $table->dropColumn('files_checked_through');
        });
    }
};
