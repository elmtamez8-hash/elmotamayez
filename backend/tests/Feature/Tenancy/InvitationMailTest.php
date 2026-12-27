<?php

declare(strict_types=1);

use App\Modules\Compliance\Models\DataProcessor;
use App\Modules\Tenancy\Mail\TeamInvitationMail;
use App\Modules\Tenancy\Models\Invitation;
use App\Modules\Tenancy\Support\InvitationMailer;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/* The team page mails its invitation; the link comes back whatever the mail did. */
beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    Sanctum::actingAs($this->owner);

    $this->invite = fn (string $email): TestResponse => $this->postJson(
        "/api/v1/workspaces/{$this->workspace->uuid}/invitations",
        ['email' => $email, 'role' => Roles::TEACHER],
    );
});

it('mails the same link it returns, to the invited address alone', function (): void {
    Mail::fake();

    $response = ($this->invite)('new@example.test')->assertCreated()->assertJsonPath('email_sent', true);

    Mail::assertSentCount(1);
    Mail::assertSent(TeamInvitationMail::class, fn (TeamInvitationMail $mail): bool => $mail->hasTo('new@example.test')
        && $mail->link === config('cms.site_url').'/invitations/'.$response->json('token'));
});

it('still invites when the mail server refuses', function (): void {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp'));

    $response = ($this->invite)('new@example.test')->assertCreated()->assertJsonPath('email_sent', false);

    expect($response->json('token'))->toBeString()
        ->and(Invitation::query()->withoutWorkspaceScope()->count())->toBe(1);
});

it('stops mailing one address past its daily ceiling, however it is typed, and still returns the link', function (): void {
    Mail::fake();

    foreach (range(1, InvitationMailer::PER_ADDRESS_PER_DAY) as $_) {
        ($this->invite)('new@example.test')->assertJsonPath('email_sent', true);
    }

    expect(($this->invite)('NEW@example.test')->assertCreated()->assertJsonPath('email_sent', false)->json('token'))->toBeString();
    ($this->invite)('other@example.test')->assertJsonPath('email_sent', true);
});

it('corrects the public register on a database that already holds the old sentence', function (): void {
    $file = app_path('Modules/Compliance/Database/Migrations/2026_12_27_000200_reword_brevo_processor_purpose.php');
    $migration = require $file;
    $old = (new ReflectionClassConstant($migration, 'OLD'))->getValue();

    $row = DataProcessor::query()->firstOrNew(['key' => 'brevo'], [
        'name' => 'Brevo', 'processing_location' => 'x', 'categories' => [], 'erasure_capability' => 'partial',
    ]);
    $row->setTranslation('purpose', 'ar', $old)->save();

    $migration->up();

    expect($row->fresh()->getTranslation('purpose', 'ar'))->toContain('الدعوة');
});
