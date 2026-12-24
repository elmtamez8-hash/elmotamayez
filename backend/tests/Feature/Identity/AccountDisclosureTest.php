<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Identity\Support\PlatformRole;
use App\Modules\Tenancy\Actions\InviteMember;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

/*
| Nobody learns who has an account here by asking (2026-12-24).
*/

const TAKEN = 'هذا البريد الإلكتروني مسجّل بالفعل.';

beforeEach(function (): void {
    $this->member = User::factory()->create(['email' => 'member@example.test', 'password' => 'Right-pass-1']);

    // Complete and valid but for the email: the parent and teacher forms share it.
    $this->form = fn (string $email): array => [
        'first_name' => 'منى',
        'email' => $email,
        'password' => 'Long-enough-1',
        'phone' => '+97455512345',
        'country' => 'QA',
        'terms_accepted' => true,
    ];
});

it('says nothing about the address to a sign-up that could never succeed', function (string $door): void {
    $errors = fn (string $email): array => $this->postJson("/api/v1/auth/register/{$door}", [
        ...($this->form)($email),
        'terms_accepted' => false,
    ])->assertUnprocessable()->json('errors');

    expect($errors('member@example.test'))->toBe($errors('nobody@example.test'))->not->toHaveKey('email');
})->with(['parent', 'teacher/step-1', 'student']);

it('still tells a person with a complete form to sign in instead', function (string $door): void {
    $this->postJson("/api/v1/auth/register/{$door}", ($this->form)('member@example.test'))
        ->assertUnprocessable()->assertJsonPath('errors.email.0', TAKEN);
})->with(['parent', 'teacher/step-1']);

it('answers a taken and a free address alike once the hourly cap is spent', function (): void {
    for ($i = 0; $i < 20; $i++) {
        $this->travel(7)->seconds(); // under the per-minute limiter, inside the hour
        $this->postJson('/api/v1/auth/register/parent', ($this->form)('member@example.test'))->assertUnprocessable();
    }

    foreach (['member@example.test', 'nobody@example.test'] as $email) {
        $this->travel(7)->seconds();
        $this->postJson('/api/v1/auth/register/parent', ($this->form)($email))->assertTooManyRequests();
    }

    expect(User::query()->where('email', 'nobody@example.test')->exists())->toBeFalse();
});

it('checks the invitation before the address on the staff sign-up', function (): void {
    $answer = fn (string $email, string $token) => $this->postJson('/api/v1/auth/register', [
        'first_name' => 'سامي',
        'email' => $email,
        'password' => 'Long-enough-1',
        'password_confirmation' => 'Long-enough-1',
        'invitation' => $token,
        'terms_accepted' => true,
    ])->assertUnprocessable();

    expect($answer('member@example.test', 'made-up')->json())->toBe($answer('nobody@example.test', 'made-up')->json());

    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $token = app(InviteMember::class)->handle($workspace, 'member@example.test', Roles::ASSISTANT_TEACHER, $owner)->plainToken;
    $answer('member@example.test', (string) $token)->assertJsonValidationErrors('email');
});

it('refuses a password reset in one sentence whoever is named', function (): void {
    $answer = fn (string $email): array => $this->postJson('/api/v1/auth/reset-password', [
        'email' => $email,
        'token' => 'made-up',
        'password' => 'Long-enough-1',
        'password_confirmation' => 'Long-enough-1',
    ])->assertUnprocessable()->json();

    expect($answer('member@example.test'))->toBe($answer('nobody@example.test'));
});

it('spends a password hash on an address it does not know', function (): void {
    Hash::partialMock()->shouldReceive('make')->once()->with('Wrong-pass-1')->andReturn('x');

    $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'Wrong-pass-1'])->assertUnprocessable();
});

it('never tests an address on the profile without the password', function (): void {
    Sanctum::actingAs(User::factory()->create(['password' => 'Mine-pass-1', 'platform_role' => PlatformRole::Student]));

    $errors = fn (string $password): array => $this->patchJson('/api/v1/auth/me', [
        'email' => 'member@example.test',
        'current_password' => $password,
    ])->assertUnprocessable()->json('errors');

    expect($errors('wrong'))->toHaveKey('current_password')->not->toHaveKey('email')
        ->and($errors('Mine-pass-1'))->toBe(['email' => [TAKEN]]);
});
