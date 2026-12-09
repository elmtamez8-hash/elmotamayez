<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The board list is `WHERE workspace_id = ? ORDER BY updated_at DESC, id DESC`
 * (`ListBoards`): the manager's list read every board of the workspace and sorted them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boards', function (Blueprint $table): void {
            $table->index(['workspace_id', 'updated_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('boards', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id', 'updated_at', 'id']);
        });
    }
};
