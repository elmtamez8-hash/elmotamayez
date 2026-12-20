<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Identity\Support\PlatformRole;
use App\Modules\LiveSessions\Actions\MakeUpAttendance;
use App\Modules\LiveSessions\Enums\AttendanceSource;
use App\Modules\LiveSessions\Enums\AttendanceStatus;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Models\SessionBooking;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Media\Enums\MediaAssetStatus;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaRole;
use App\Modules\Media\Events\PlaybackSustained;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\RecordingView;
use App\Modules\Media\Support\MediaPersonalData;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Tenancy\Models\PlatformSetting;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Shared\Contracts\SessionAttendanceDirectory;
use App\Shared\Data\DataSubject;
use App\Shared\Support\ErasureMode;
use App\Shared\Support\GuardianPermission;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\MediaFixtures;

/*
| Spec 042 — a missed session is made up by PLAYING its recording or taking its
| file, through the doors a student's browser really calls:
| `POST /lessons/{lesson}/playback` · `POST /playback/{grant}/renew` ·
| `GET /playback/{grant}/stream`.
|
| The recording here is 600 s long, so the line is 150 s — and every renewal stays
| inside the 300 s grant TTL, or the grant is dead before the case reaches the
| moment it is about.
*/

uses(MediaFixtures::class);

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();

    $this->lesson = $this->lessonWithVideo($this->workspace);
    $this->lesson->mediaAsset->forceFill(['duration_seconds' => 600])->save();

    $this->session = app(WorkspaceContext::class)->forWorkspace($this->workspace, function (): ClassSession {
        $profile = TeacherProfile::factory()->create(['user_id' => $this->owner->getKey()]);

        return ClassSession::factory()->create([
            'teacher_profile_id' => $profile->getKey(),
            'course_id' => $this->lesson->course_id,
            // Delivered AND judged: `attended_seats` null is the «open to
            // everyone» deploy-window arm, which would let the stranger case in.
            'starts_at' => now()->subDay()->subHour(),
            'ends_at' => now()->subDay(),
            'delivered_at' => now()->subDay(),
            'recording_published_at' => now()->subDay(),
            'attended_seats' => 1,
        ]);
    });

    $this->lesson->forceFill(['class_session_id' => $this->session->getKey()])->save();

    // A seat holder who was charged for the hour but never came — the student
    // this line exists for. A closure, not a file-level function, because it
    // calls the fixture trait's protected helpers.
    $this->absentee = function (?int $stampWorkspaceId = null): User {
        $student = User::factory()->create(['platform_role' => PlatformRole::Student]);

        if ($stampWorkspaceId !== null) {
            // ⚠️ forceFill: `last_workspace_id` is guarded, and `create([...])`
            // would drop it in silence and rebuild the null-context student.
            $student->forceFill(['last_workspace_id' => $stampWorkspaceId])->save();
        }

        SessionBooking::factory()->create([
            'workspace_id' => $this->workspace->getKey(),
            'class_session_id' => $this->session->getKey(),
            'student_user_id' => $student->getKey(),
        ]);

        attendanceRow($this->workspace, $this->session, $student, AttendanceStatus::Absent, charged: true);

        $this->enrolledViewer($this->workspace, $this->lesson, $student);

        return $student;
    };
});

function watchedWiringRow(ClassSession $session, User $user): Attendance
{
    return Attendance::withoutWorkspaceScope()
        ->where('class_session_id', $session->getKey())
        ->where('student_user_id', $user->getKey())
        ->firstOrFail();
}

/** Opens the recording and plays the given stretches after that many seconds. */
function playFor(object $test, int $seconds, mixed $played): TestResponse
{
    $grant = $test->postJson("/api/v1/lessons/{$test->lesson->uuid}/playback")->assertOk()->json('grant');
    $test->travel($seconds)->seconds();

    return $test->postJson("/api/v1/playback/{$grant}/renew", ['position_seconds' => 1, 'played' => $played])->assertOk();
}

it('lifts the absence once a quarter of it was really played', function (): void {
    $student = ($this->absentee)();

    $this->postJson("/api/v1/lessons/{$this->lesson->uuid}/playback")->assertOk()
        ->assertJsonPath('make_up.state', 'open')
        ->assertJsonPath('make_up.watched_seconds', 0)
        ->assertJsonPath('make_up.required_seconds', 150);

    playFor($this, 120, [[0, 120]])->assertJsonPath('make_up.watched_seconds', 120);
    expect(watchedWiringRow($this->session, $student)->status)->toBe(AttendanceStatus::Absent);

    // A second viewing, another device: the total is the person's, not the grant's.
    playFor($this, 60, [[300, 360]]);

    $row = watchedWiringRow($this->session, $student);

    expect($row->status)->toBe(AttendanceStatus::Present)
        ->and($row->source)->toBe(AttendanceSource::Recording)
        ->and($row->auto_status)->toBe(AttendanceStatus::Absent)
        ->and($row->made_up_at)->not->toBeNull()
        ->and($row->recording_watched_at)->not->toBeNull()
        // No money and no presence in the room came with it.
        ->and($row->first_joined_at)->toBeNull();

    $this->postJson("/api/v1/lessons/{$this->lesson->uuid}/playback")->assertJsonPath('make_up.state', 'counted');

    // Watching on moves neither stamp.
    $made = $row->made_up_at?->toIso8601String();
    playFor($this, 100, [[360, 460]]);
    expect(watchedWiringRow($this->session, $student)->made_up_at?->toIso8601String())->toBe($made);
});

it('counts nothing for a seek, a pause, a replay or a page left open', function (): void {
    $student = ($this->absentee)();

    // Four minutes open, ten seconds at each end of the bar, one of them twice.
    playFor($this, 240, [[0, 10], [590, 600], [0, 10]])->assertJsonPath('make_up.watched_seconds', 20);
    playFor($this, 240, [])->assertJsonPath('make_up.watched_seconds', 20);

    expect(watchedWiringRow($this->session, $student)->status)->toBe(AttendanceStatus::Absent);
});

it('refuses a claim the clock does not allow, however often it is sent', function (): void {
    $student = ($this->absentee)();

    $grant = $this->postJson("/api/v1/lessons/{$this->lesson->uuid}/playback")->assertOk()->json('grant');

    // 10 seconds in: at double speed plus the slack that is 35 seconds, once.
    $this->travel(10)->seconds();
    $end = 0;

    foreach (range(1, 30) as $ignored) {
        $end += 15;
        $this->postJson("/api/v1/playback/{$grant}/renew", ['played' => [[0, $end]]])->assertOk();
    }

    $this->postJson("/api/v1/playback/{$grant}/renew", ['played' => [[0, 600]]])->assertOk()
        ->assertJsonPath('make_up.watched_seconds', 30);

    expect(watchedWiringRow($this->session, $student)->status)->toBe(AttendanceStatus::Absent);
});

it('allows double speed and two devices on one account', function (): void {
    ($this->absentee)();

    $first = $this->postJson("/api/v1/lessons/{$this->lesson->uuid}/playback")->assertOk()->json('grant');
    $second = $this->postJson("/api/v1/lessons/{$this->lesson->uuid}/playback")->assertOk()->json('grant');

    $this->travel(60)->seconds();
    $this->postJson("/api/v1/playback/{$first}/renew", ['played' => [[0, 60]]])
        ->assertJsonPath('make_up.watched_seconds', 60);
    $this->postJson("/api/v1/playback/{$second}/renew", ['played' => [[200, 260]]])
        ->assertJsonPath('make_up.watched_seconds', 120);
});

it('never refuses a renewal over a malformed report', function (mixed $played): void {
    ($this->absentee)();

    playFor($this, 30, $played)->assertJsonPath('make_up.watched_seconds', 0);
})->with([
    'text' => ['everything'],
    'not pairs' => [[1, 2, 3]],
    'backwards' => [[[50, 10]]],
    'words' => [[['a', 'b']]],
    'past the end' => [[[700, 900]]],
]);

it('does not touch a mark the recording may not lift', function (array $columns): void {
    $student = ($this->absentee)();
    $row = watchedWiringRow($this->session, $student);
    $row->forceFill($columns)->save();
    $before = $row->refresh()->status;

    $this->withoutExceptionHandling();
    app(MakeUpAttendance::class)->handle($this->session, $student, AttendanceSource::Recording, now());

    expect(watchedWiringRow($this->session, $student)->status)->toBe($before)
        ->and(watchedWiringRow($this->session, $student)->made_up_at)->toBeNull()
        ->and(app(SessionAttendanceDirectory::class)->makeUpFor($student, (int) $this->session->getKey()))->toBeNull();
})->with([
    'the teacher wrote it' => [['source' => 'manual', 'overridden_at' => '2026-01-01 00:00:00']],
    'removed from the room' => [['removed_at' => '2026-01-01 00:00:00']],
    'excused' => [['status' => 'excused']],
    'already late' => [['status' => 'late']],
]);

it('closes after the deadline, counted from the first publication', function (): void {
    $student = ($this->absentee)();
    $published = $this->session->recording_published_at;
    $lift = app(MakeUpAttendance::class);

    expect($lift->handle($this->session, $student, AttendanceSource::Recording, $published->copy()->addDays(7)->addSecond()))->toBeFalse()
        // Done in time, written late: the queue's clock is not the student's.
        ->and($this->travel(20)->days() ?? $lift->handle($this->session, $student, AttendanceSource::Recording, $published->copy()->addDays(6)))->toBeTrue();
});

it('makes up nothing for a lesson that never took place', function (): void {
    $student = ($this->absentee)();
    $this->session->forceFill(['delivered_at' => null])->save();

    expect(app(MakeUpAttendance::class)->handle($this->session, $student, AttendanceSource::Recording, now()))->toBeFalse();
});

it('records it for a student stamped with another teacher workspace', function (): void {
    [$elsewhere] = $this->createWorkspaceWithOwner();
    $student = ($this->absentee)((int) $elsewhere->getKey());

    playFor($this, 160, [[0, 160]]);

    expect(watchedWiringRow($this->session, $student)->status)->toBe(AttendanceStatus::Present);
});

it('asks again on the next renewal when the first write was lost', function (): void {
    $student = ($this->absentee)();
    playFor($this, 160, [[0, 160]]);

    // As if the queued job had died: the viewing is on record, the mark is not.
    watchedWiringRow($this->session, $student)->forceFill([
        'status' => AttendanceStatus::Absent, 'source' => AttendanceSource::Automatic, 'made_up_at' => null,
    ])->save();

    playFor($this, 10, []);

    expect(watchedWiringRow($this->session, $student)->status)->toBe(AttendanceStatus::Present);
});

it('keeps the video and the file working when the counting breaks', function (): void {
    ($this->absentee)();
    $grant = $this->postJson("/api/v1/lessons/{$this->lesson->uuid}/playback")->assertOk()->json('grant');

    Schema::drop('recording_views');

    $this->postJson("/api/v1/playback/{$grant}/renew", ['played' => [[0, 5]]])->assertOk()->assertJsonPath('make_up', null);
    $this->postJson("/api/v1/lessons/{$this->lesson->uuid}/playback")->assertOk()->assertJsonPath('make_up', null);
});

it('counts from the end of the lesson when it has no recording', function (): void {
    $student = ($this->absentee)();
    $this->session->forceFill(['recording_published_at' => null])->save();
    $lift = app(MakeUpAttendance::class);
    $end = $this->session->refresh()->ends_at;

    expect($lift->handle($this->session, $student, AttendanceSource::File, $end->copy()->addDays(7)->addSecond()))->toBeFalse()
        ->and($lift->handle($this->session, $student, AttendanceSource::File, $end->copy()->addDays(7)))->toBeTrue();
});

it('lifts nothing for an event queued before the measurement changed', function (): void {
    $student = ($this->absentee)();

    PlaybackSustained::dispatch((int) $this->lesson->mediaAsset->getKey(), (int) $student->getKey());

    expect(watchedWiringRow($this->session, $student)->recording_watched_at)->not->toBeNull()
        ->and(watchedWiringRow($this->session, $student)->status)->toBe(AttendanceStatus::Absent);
});

it('corrects the guardian who was told of the absence, and nobody who was not', function (bool $told): void {
    $student = ($this->absentee)();
    $guardian = guardianOf($student, [GuardianPermission::Attendance]);

    if ($told) {
        watchedWiringRow($this->session, $student)->forceFill(['report_sent_at' => now()])->save();
    }

    playFor($this, 160, [[0, 160]]);
    playFor($this, 160, [[160, 320]]);

    $notices = Notification::query()->forRecipient($guardian)
        ->where('type', NotificationType::SessionReport->value)->get();

    expect($notices)->toHaveCount($told ? 1 : 0);

    if ($told) {
        expect($notices->first()->body)->toContain('حاضر — شاهد التسجيل')->toContain('تم تعويض الغياب بمشاهدة تسجيل الحصة');
    }
})->with(['told' => [true], 'not told' => [false]]);

it('counts taking the file only when a person pressed it and may keep it', function (bool $downloadable, string $query, bool $counts): void {
    $student = ($this->absentee)();

    $file = MediaAsset::factory()->create([
        'workspace_id' => $this->workspace->getKey(),
        'owner_type' => Lesson::class,
        'owner_id' => $this->lesson->getKey(),
        'status' => MediaAssetStatus::Ready,
        'kind' => MediaKind::Document,
        'role' => MediaRole::Attachment,
        'is_downloadable' => $downloadable,
    ]);
    Storage::disk('local')->put((string) $file->provider_asset_id, 'pdf');

    $grant = $this->postJson("/api/v1/lessons/{$this->lesson->uuid}/assets/{$file->uuid}/playback")->assertOk()->json('grant');
    $this->get("/api/v1/playback/{$grant}/stream{$query}")->assertSuccessful();

    $row = watchedWiringRow($this->session, $student);

    expect($row->status)->toBe($counts ? AttendanceStatus::Present : AttendanceStatus::Absent)
        ->and($row->source)->toBe($counts ? AttendanceSource::File : AttendanceSource::Automatic);
})->with([
    'pressed' => [true, '?download=1', true],
    'only opened by the page' => [true, '', false],
    'view only' => [false, '?download=1', false],
]);

it('exports what was watched and erases it inside the batch limit', function (): void {
    $student = ($this->absentee)();
    playFor($this, 60, [[0, 60]]);

    $subject = new DataSubject(user: $student, workspaceIds: [(int) $this->workspace->getKey()]);
    $data = app(MediaPersonalData::class);

    expect(json_encode(iterator_to_array($data->export($subject), false)))->toContain('"watched_seconds":60');

    // One grant and one view: a batch of one takes them one at a time.
    expect($data->erase($subject, ErasureMode::cases()[0], 1))->toBe(1)
        ->and(RecordingView::query()->count())->toBe(1)
        ->and($data->erase($subject, ErasureMode::cases()[0], 1))->toBe(1)
        ->and(RecordingView::query()->count())->toBe(0)
        ->and($data->erase($subject, ErasureMode::cases()[0], 1))->toBe(0);
});

it('lowers the stored threshold only where it is still the old default', function (float $stored, float $after): void {
    PlatformSettings::set('media.watched_share', $stored);

    (require base_path('app/Modules/Tenancy/Database/Migrations/2026_12_20_000300_lower_watched_share_setting.php'))->up();

    expect((float) PlatformSetting::query()->find('media.watched_share')->value)->toBe($after);
})->with(['old default' => [0.5, 0.25], 'chosen' => [0.4, 0.4]]);

it('records nothing for an enrolled student who never received the hour', function (): void {
    $stranger = User::factory()->create(['platform_role' => PlatformRole::Student]);
    $this->enrolledViewer($this->workspace, $this->lesson, $stranger);

    $this->postJson("/api/v1/lessons/{$this->lesson->uuid}/playback")->assertForbidden();

    expect(Attendance::withoutWorkspaceScope()->whereNotNull('recording_watched_at')->count())->toBe(0)
        ->and(Attendance::withoutWorkspaceScope()->where('student_user_id', $stranger->getKey())->exists())->toBeFalse();
});

it('does not mark the teacher as having watched their own lesson', function (): void {
    attendanceRow($this->workspace, $this->session, $this->owner, AttendanceStatus::Present);

    Sanctum::actingAs($this->owner);
    $this->asGuest();
    $auth = $this->sessionFor($this->owner);
    $auth->forceFill(['token_id' => $this->owner->currentAccessToken()->getKey()])->save();

    playFor($this, 160, [[0, 160]])->assertJsonPath('make_up', null);

    expect(watchedWiringRow($this->session, $this->owner)->recording_watched_at)->toBeNull();
});
