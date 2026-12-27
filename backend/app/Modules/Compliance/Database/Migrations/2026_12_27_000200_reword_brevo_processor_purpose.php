<?php

declare(strict_types=1);

use App\Modules\Compliance\Models\DataProcessor;
use Illuminate\Database\Migrations\Migration;

/**
 * The public register said Brevo delivers the password-reset link «alone». It also
 * carries email confirmation and, since 2026-12-27, academy invitations. The seeder
 * is `firstOrCreate`, so an existing row never receives its new wording.
 */
return new class extends Migration
{
    private const OLD = 'يوصل رسائل البريد الإلكتروني من المنصّة إليك — اليومَ رابطُ استعادة كلمة المرور وحده.';

    private const NEW = 'يوصل رسائل البريد الإلكتروني من المنصّة إليك: تأكيد البريد، واستعادة كلمة المرور، والدعوة إلى الانضمام لأكاديمية.';

    public function up(): void
    {
        $row = DataProcessor::query()->where('key', 'brevo')->first();

        // Only the sentence we wrote: a wording changed since is not ours to replace.
        if ($row !== null && $row->getTranslation('purpose', 'ar', false) === self::OLD) {
            $row->setTranslation('purpose', 'ar', self::NEW)->save();
        }
    }

    public function down(): void
    {
        // The old sentence was not true; there is nothing to go back to.
    }
};
