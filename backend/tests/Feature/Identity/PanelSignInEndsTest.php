<?php

declare(strict_types=1);

use App\Filament\Auth\PanelLogin;
use App\Models\User;
use App\Modules\Compliance\Support\Anonymiser;
use App\Modules\Identity\Actions\TerminateAuthSession;
use App\Modules\Identity\Models\AuthSession;
use App\Modules\Identity\Support\SessionEndReason;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Ending a device ends it, and a limit counts the account and not its spelling (2026-12-24).
*/

it('records the id the browser keeps after /admin/login, and offers no «تذكّرني»', function (): void {
    $admin = User::factory()->create(['is_super_admin' => true, 'password' => 'Right-pass-1']);

    // Livewire's harness runs no `StartSession`; the browser's request has one.
    app()->rebinding('request', fn ($app, $request) => $request->setLaravelSession($app['session.store']));

    Livewire::test(PanelLogin::class)
        ->assertDontSee('data.remember')
        ->set('data.email', $admin->email)
        ->set('data.password', 'Right-pass-1')
        ->set('data.remember', true)
        ->call('authenticate')
        ->assertHasNoErrors();

    $this->assertAuthenticatedAs($admin, 'web');

    $row = AuthSession::query()->where('user_id', $admin->getKey())->sole();
    expect($row->session_id)->toBe(session()->getId())
        ->and(cookie()->getQueuedCookies())->toBe([]);

    $before = $admin->refresh()->remember_token;
    app(TerminateAuthSession::class)->handle($row, SessionEndReason::Manual);
    expect($admin->refresh()->remember_token)->not->toBe($before);
});

it('refuses a panel ticket whose token was revoked before it was spent', function (): void {
    $admin = User::factory()->create(['is_super_admin' => true]);
    $token = $admin->createToken('web');
    $ticket = function () use ($token): string {
        $url = $this->withToken($token->plainTextToken)->postJson('/api/v1/auth/panel-ticket')->assertOk()->json('url');
        app('auth')->forgetGuards();
        $this->withoutToken();

        return $url;
    };

    $this->get($ticket())->assertRedirect();

    $late = $ticket();
    $token->accessToken->delete();
    $this->get($late)->assertForbidden();
});

it('mails one confirmation a minute and five an hour', function (): void {
    Notification::fake();
    $user = User::factory()->unverified()->create();
    Sanctum::actingAs($user);
    $ask = fn () => $this->postJson('/api/v1/auth/email/verification-notification');

    $ask()->assertOk();
    $ask()->assertTooManyRequests();

    for ($i = 0; $i < 6; $i++) {
        $this->travel(61)->seconds();
        $ask();
    }

    Notification::assertSentToTimes($user, VerifyEmail::class, 5);
});

it('keeps a guessed sign-in from spending the owner s own recovery', function (): void {
    User::factory()->create(['email' => 'victim@example.test']);

    foreach (range(1, 6) as $i) {
        $last = $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
            ->postJson('/api/v1/auth/login', ['email' => 'victim@example.test', 'password' => 'nope']);
    }

    $last->assertTooManyRequests();
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
        ->postJson('/api/v1/auth/forgot-password', ['email' => 'victim@example.test'])->assertOk();
});

it('counts every spelling the database reads as one account', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Only MySQL folds accents; nightly.yml runs this.');
    }

    User::factory()->create(['email' => 'victim@example.test']);

    foreach (['victim', 'víctim', 'vìctim', 'vïctim', 'vîctim', 'viçtim'] as $i => $name) {
        $last = $this->withServerVariables(['REMOTE_ADDR' => "10.0.1.{$i}"])
            ->postJson('/api/v1/auth/login', ['email' => "{$name}@example.test", 'password' => 'nope']);
    }

    $last->assertTooManyRequests();
});

it('writes an erasure address nobody could have registered first', function (): void {
    $anonymiser = app(Anonymiser::class);

    expect($anonymiser->email(5))->not->toBe($anonymiser->email(5))
        ->and(Anonymiser::isAnonymised($anonymiser->email(5)))->toBeTrue()
        ->and(Anonymiser::isAnonymised('anonymised+me@example.test'))->toBeFalse();
});
