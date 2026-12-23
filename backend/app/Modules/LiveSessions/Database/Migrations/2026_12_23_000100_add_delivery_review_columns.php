<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| A lesson whose host the broadcast service never saw waits for the platform's
| decision before anybody is charged or paid (owner decision 2026-12-23).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table): void {
            $table->timestamp('broadcast_seen_at')->nullable();
        });

        Schema::table('class_sessions', function (Blueprint $table): void {
            $table->timestamp('delivery_review_requested_at')->nullable()->index();
            $table->timestamp('delivery_review_decided_at')->nullable();
            $table->boolean('delivery_review_accepted')->nullable();
            $table->unsignedBigInteger('delivery_review_decided_by')->nullable();
            $table->string('delivery_review_note', 500)->nullable();
        });

        // A lesson already running when this lands was never asked about, and
        // its host may have sent their last beat: it is not held for that.
        DB::table('attendances')
            ->whereNotNull('first_joined_at')
            ->whereIn('class_session_id', DB::table('class_sessions')->select('id')->where('status', 'live'))
            ->update(['broadcast_seen_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('class_sessions', function (Blueprint $table): void {
            $table->dropIndex(['delivery_review_requested_at']);
        });

        Schema::table('class_sessions', function (Blueprint $table): void {
            $table->dropColumn([
                'delivery_review_requested_at',
                'delivery_review_decided_at',
                'delivery_review_accepted',
                'delivery_review_decided_by',
                'delivery_review_note',
            ]);
        });

        Schema::table('attendances', function (Blueprint $table): void {
            $table->dropColumn('broadcast_seen_at');
        });
    }
};
