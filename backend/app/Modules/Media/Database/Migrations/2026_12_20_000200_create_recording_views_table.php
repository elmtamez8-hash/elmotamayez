<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Spec 042 — which parts of a session's recording one person has really played.
|
| One row per (file, person), across every visit and device. `ranges` holds
| merged `[[start, end], …]` in whole seconds and `covered_seconds` is their sum,
| which only ever grows — so it doubles as the version a conditional UPDATE
| compares against. `budget_from` is where the next stretch of wall-clock time
| starts being spent (research R2).
|
| `workspace_id` is context and carries no index: nothing looks rows up by it.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recording_views', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('media_asset_id');
            $table->unsignedBigInteger('user_id')->index();
            $table->json('ranges');
            $table->unsignedInteger('covered_seconds')->default(0);
            $table->timestamp('budget_from')->nullable();
            $table->timestamps();

            $table->unique(['media_asset_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recording_views');
    }
};
