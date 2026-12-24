<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assessments\Models\Accommodation;
use App\Modules\Assessments\Models\GradingRecord;
use App\Modules\Assessments\Models\Submission;
use App\Modules\Assessments\Models\UnlockExemption;
use App\Modules\Assessments\Support\AssessmentsPersonalData;
use App\Shared\Data\DataSubject;
use App\Shared\Support\ErasureMode;
use App\Shared\Support\ExpiryBehaviour;
use App\Shared\Support\GuardianPermission;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    [$this->workspace] = $this->createWorkspaceWithOwner();
    $this->subject = User::factory()->create();
    $this->classmate = User::factory()->create();

    foreach ([$this->subject, $this->classmate] as $student) {
        $own = ['workspace_id' => $this->workspace->getKey(), 'student_user_id' => $student->getKey()];
        $submission = Submission::factory()->create([...$own, 'answer_text' => 'my answer', 'feedback' => 'my feedback']);
        $submission->addMedia(UploadedFile::fake()->create('homework.pdf', 10))->toMediaCollection('submission');
        Accommodation::factory()->create([...$own, 'reason' => 'my reason']);
        UnlockExemption::factory()->create([...$own, 'class_session_id' => 1, 'reason' => 'my exemption']);
        $answer = answerRow((int) $this->workspace->getKey(), $student, (int) practiceQuestion($this->workspace, 'q')->getKey(), true);
        GradingRecord::factory()->create(['workspace_id' => $this->workspace->getKey(), 'answer_id' => $answer->getKey(), 'comment' => 'my comment']);
    }

    $this->owner = app(AssessmentsPersonalData::class);
    $this->left = fn (string $table): int => DB::table($table)->count();
});

it('hands over the homework, the notes on it and the reasons written about the student', function (): void {
    $text = fn (?array $scope): string => (string) json_encode(iterator_to_array(
        $this->owner->export(new DataSubject($this->subject, grantedScope: $scope)), false));

    foreach (['my answer', 'homework.pdf', 'my feedback', 'my reason', 'my exemption', 'my comment'] as $piece) {
        expect($text(null))->toContain($piece)
            ->and($text([GuardianPermission::Attendance]))->not->toContain($piece);
    }
});

it('erases them with the file, and leaves a classmate alone', function (int $limit): void {
    $subject = new DataSubject($this->subject);

    // The real walk: a batch smaller than its limit is the last one.
    while ($this->owner->erase($subject, ErasureMode::Delete, $limit) >= $limit);

    expect($this->owner->erase($subject, ErasureMode::Delete, $limit))->toBe(0);

    foreach (['submissions', 'accommodations', 'unlock_exemptions', 'grading_records', 'exam_answers', 'media'] as $table) {
        expect(($this->left)($table))->toBe(1, $table);
    }

    expect(Storage::disk('local')->allFiles())->toHaveCount(1);
})->with([1, 100]);

it('expires what is old, and an accommodation only after it ended', function (): void {
    $expire = fn (string $category): int => $this->owner->expire(
        $category, CarbonImmutable::now()->addDay(), ExpiryBehaviour::Delete, 100, [$this->classmate->getKey()]);

    expect($expire('submission'))->toBe(1)
        ->and($expire('unlock_exemption'))->toBe(1)
        ->and($expire('accommodation'))->toBe(0);

    Accommodation::query()->withoutWorkspaceScope()->update(['revoked_at' => now()]);
    expect($expire('accommodation'))->toBe(1);
});
