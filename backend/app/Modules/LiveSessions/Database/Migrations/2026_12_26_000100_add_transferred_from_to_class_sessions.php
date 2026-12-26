<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Whose lesson this was before its course changed hands: the students may have
| paid at that teacher's rate, so settlement pays the lower of the two (owner
| decision 2026-12-26). Null: never moved. Written by `TransferCourse` alone.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_sessions', function (Blueprint $table): void {
            $table->unsignedBigInteger('transferred_from_profile_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('class_sessions', function (Blueprint $table): void {
            $table->dropColumn('transferred_from_profile_id');
        });
    }
};
