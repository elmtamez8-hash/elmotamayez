<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Identity\Actions\EnableTwoFactor;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;

/*
| `/admin` is closed to an officer with no second factor.
|
| The environment stays `testing`: `local` is the one exempt value, so setting it
| here would empty the file of its meaning.
*/

it('sends an officer with no second factor to the enrolment screen', function (): void {
    $admin = User::factory()->superAdmin()->create();

    $this->actingAs($admin)->get('/admin')
        ->assertRedirect(config('cms.site_url').'/settings/security?from=admin');

    // And they can still leave.
    $this->post('/admin/logout')->assertRedirect();
    $this->assertGuest('web');
});

it('opens for an officer whose second factor is confirmed', function (): void {
    $this->actingAs(User::factory()->superAdmin()->withTwoFactor()->create())
        ->get('/admin')->assertSuccessful();
});

it('does not count an enrolment that was started and left', function (): void {
    $admin = User::factory()->superAdmin()->create();
    app(EnableTwoFactor::class)->handle($admin);

    $this->actingAs($admin)->get('/admin')->assertRedirect();

    // ⚠️ And the panel's own sign-in must not ask for a code either: no app
    // holds that secret, so the question would lock its owner out.
    Filament::setCurrentPanel('admin');
    expect(MultiFactorChallenge::make()->hasEnabledProviders($admin->refresh()))->toBeFalse();

    $enrolled = User::factory()->superAdmin()->withTwoFactor()->create();
    expect(MultiFactorChallenge::make()->hasEnabledProviders($enrolled))->toBeTrue();
});

it('leaves local development alone', function (): void {
    config(['app.env' => 'local']);

    $this->actingAs(User::factory()->superAdmin()->create())->get('/admin')->assertSuccessful();
});
