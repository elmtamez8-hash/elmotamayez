<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Who chose this seat: the student (false), or the group's timetable (true). A
| seat the system took after the free-cancellation deadline had passed is free
| to give back, and is not charged when its holder does not come.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('session_bookings', function (Blueprint $table): void {
            $table->boolean('auto_seated')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('session_bookings', function (Blueprint $table): void {
            $table->dropColumn('auto_seated');
        });
    }
};
