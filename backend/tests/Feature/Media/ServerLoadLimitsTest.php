<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Marketplace\Actions\SetAvailability;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Marketplace\Support\AvailabilityRules;
use App\Modules\Notifications\Actions\SavePushSubscription;
use App\Modules\Notifications\Models\PushSubscription;
use App\Modules\Whiteboard\Models\Board;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/* What one person may make the server hold or do at once. */

it('keeps the list of lesson columns whole, minus the text', function (): void {
    expect(collect(Schema::getColumnListing('lessons'))->sort()->values()->all())
        ->toBe(collect([...Lesson::LIST_COLUMNS, 'content'])->sort()->values()->all());
});

it('keeps the ten devices seen last', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 12) as $i) {
        $this->travel(1)->minutes();
        app(SavePushSubscription::class)->handle($user, "https://fcm.googleapis.com/fcm/send/{$i}", 'k', 'a', null);
    }

    expect(PushSubscription::query()->where('user_id', $user->id)->orderBy('id')->pluck('endpoint')->all())
        ->toHaveCount(10)
        ->each->not->toEndWith('/1')
        ->and(PushSubscription::query()->where('endpoint', 'like', '%/12')->exists())->toBeTrue();
});

it('refuses a week cut into more windows than it can honestly have', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);
    $profile = TeacherProfile::factory()->create(['workspace_id' => $workspace->getKey(), 'user_id' => $owner->getKey()]);
    $slots = array_map(fn (int $i): array => [
        'day_of_week' => intdiv($i, 20),
        'start_time' => sprintf('%02d:00', $i % 20),
        'end_time' => sprintf('%02d:30', $i % 20),
    ], range(0, AvailabilityRules::MAX_SLOTS));

    expect(fn () => app(SetAvailability::class)->handle($profile, $slots, 'Asia/Qatar'))->toThrow(DomainException::class);

    array_pop($slots);
    app(SetAvailability::class)->handle($profile, $slots, 'Asia/Qatar');
    expect($profile->availabilitySlots()->count())->toBe(AvailabilityRules::MAX_SLOTS);
});

it('opens one whole board at a time for one person, and never holds up the first screen', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);
    $board = Board::factory()->withPages(1)->create([
        'workspace_id' => $workspace->getKey(), 'owner_user_id' => $owner->getKey(),
    ]);
    Sanctum::actingAs($owner);

    $lock = Cache::lock('board-open:'.$owner->getKey(), 60);
    expect($lock->get())->toBeTrue();

    $this->getJson("/api/v1/boards/{$board->uuid}?scenes=first")->assertOk();
    $this->getJson("/api/v1/boards/{$board->uuid}")->assertStatus(429);

    $lock->release();
    $this->getJson("/api/v1/boards/{$board->uuid}")->assertOk()->assertJsonPath('uuid', $board->uuid);
    $this->getJson("/api/v1/boards/{$board->uuid}")->assertOk();
});
