<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
| Accounts erased before the erasure covered the photo.
|
| Found by the FILE NAME (`avatars/{user uuid}-….jpg`), not by the column: a
| teacher's column was already cleared, and their file left with nothing naming it.
*/
return new class extends Migration
{
    public function up(): void
    {
        $erased = DB::table('users')->where('email', 'like', 'anonymised+%')->pluck('uuid', 'id');

        if ($erased->isEmpty()) {
            return;
        }

        $disk = Storage::disk('public');
        $uuids = $erased->flip();

        foreach ($disk->files('avatars') as $file) {
            if ($uuids->has(substr(basename($file), 0, 36))) {
                $disk->delete($file);
            }
        }

        foreach ($erased->keys()->chunk(500) as $ids) {
            DB::table('student_profiles')->whereIn('user_id', $ids)->update(['avatar_path' => null]);
        }
    }

    public function down(): void
    {
        // An erased photo does not come back.
    }
};
