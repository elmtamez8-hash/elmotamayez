<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Jobs\DeliverNotificationJob;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Support\NotificationChannel;
use App\Modules\Notifications\Support\NotificationType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

/*
| Query budgets for the two hottest notification reads.
|
| - A dispatch reads the recipient's preference row ONCE, however many external
|   channels then ask for its digest window. It used to read the same row once
|   for the channel list and twice more per external channel.
| - The feed's unread badge comes out of the same GROUP BY that builds the
|   category strip — summed over EVERY grouped type — instead of a
|   COUNT(*) of its own beside it.
*/

/** @return list<string> */
function notificationQueriesDuring(callable $run, string $table): array
{
    $seen = [];

    DB::listen(function ($query) use (&$seen, $table): void {
        if (str_contains($query->sql, $table)) {
            $seen[] = $query->sql;
        }
    });

    $run();

    return $seen;
}

it('reads the recipient preference row once per dispatch, with an external channel and a digest window', function (): void {
    Queue::fake([DeliverNotificationJob::class]);
    configureWhatsApp();
    approveWhatsAppTemplate(NotificationType::SessionReport->value);

    $student = withVerifiedWhatsApp();

    NotificationPreference::query()->create([
        'user_id' => $student->getKey(),
        'type' => NotificationType::SessionReport->value,
        'channels' => [NotificationChannel::InApp->value, NotificationChannel::WhatsApp->value],
        'digest_window_minutes' => 30,
    ]);

    $reads = notificationQueriesDuring(fn () => app(DispatchNotification::class)->handle(new NotificationRequest(
        recipient: $student,
        type: NotificationType::SessionReport,
        variables: [
            'title' => 'حصّة الجبر',
            'student_name' => $student->name,
            'status' => 'حاضرة',
            'minutes' => '45',
            'note' => 'أداء جيّد',
        ],
        subject: $student,
    )), 'notification_preferences');

    expect($reads)->toHaveCount(1);

    // The digest window still applies to the external channel it was read for.
    $whatsApp = Notification::query()->sole()->deliveries()
        ->where('channel', NotificationChannel::WhatsApp->value)->sole();

    expect($whatsApp->deferred_until)->not->toBeNull();
});

it('takes the feed unread count from the category tally, with no COUNT of its own', function (): void {
    $user = User::factory()->create();

    foreach ([NotificationType::ExamResult, NotificationType::SessionReport] as $type) {
        Notification::factory()->create(['recipient_user_id' => $user->getKey(), 'type' => $type->value]);
    }

    Notification::factory()->read()->create([
        'recipient_user_id' => $user->getKey(),
        'type' => NotificationType::SessionCancelled->value,
    ]);

    // Somebody else's unread notice is not this reader's badge.
    Notification::factory()->create([
        'recipient_user_id' => User::factory()->create()->getKey(),
        'type' => NotificationType::ExamResult->value,
    ]);

    Sanctum::actingAs($user);

    $response = null;
    $reads = notificationQueriesDuring(function () use (&$response): void {
        $response = $this->getJson('/api/v1/notifications')->assertOk();
    }, '"notifications"');

    expect($response->json('meta.unread_count'))->toBe(2)
        // The page, its paginator count, and the category tally — no fourth COUNT.
        ->and($reads)->toHaveCount(3);
});
