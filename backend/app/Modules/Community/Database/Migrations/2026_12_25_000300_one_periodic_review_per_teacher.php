<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Two teachers of one academy who share a student each write their own review. */
return new class extends Migration
{
    private const OLD = 'periodic_reviews_period_unique';

    private const NEW = 'periodic_reviews_author_period_unique';

    public function up(): void
    {
        if (! Schema::hasIndex('periodic_reviews', self::NEW)) {
            Schema::table('periodic_reviews', fn (Blueprint $table) => $table->unique(
                ['workspace_id', 'student_user_id', 'period_start', 'period_end', 'teacher_user_id'],
                self::NEW,
            ));
        }

        if (Schema::hasIndex('periodic_reviews', self::OLD)) {
            Schema::table('periodic_reviews', fn (Blueprint $table) => $table->dropUnique(self::OLD));
        }
    }

    public function down(): void
    {
        Schema::table('periodic_reviews', fn (Blueprint $table) => $table->unique(
            ['workspace_id', 'student_user_id', 'period_start', 'period_end'],
            self::OLD,
        ));
        Schema::table('periodic_reviews', fn (Blueprint $table) => $table->dropUnique(self::NEW));
    }
};
