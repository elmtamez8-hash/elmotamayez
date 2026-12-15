<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Sanctum\Sanctum;

/*
| The product is Arabic-only, and Laravel's JSON responses default to no
| encoding flags, so every Arabic letter went out as a six-byte `\u06XX`
| escape instead of its two UTF-8 bytes — on every title, name, label and
| error message of every response. `App\Http\JsonResponseFactory` ORs
| `JSON_UNESCAPED_UNICODE` into every `response()->json()`, which is the
| path every API Resource, every controller and the 422 handler end in.
|
| Slashes stay escaped and U+2028/U+2029 stay escaped: only the letters change.
*/

it('sends Arabic in a resource body as UTF-8 text, never as \\u escapes', function (): void {
    Sanctum::actingAs(User::factory()->create(['first_name' => 'خالد', 'last_name' => 'المتميز']));

    $body = (string) $this->getJson('/api/v1/auth/me')->assertOk()->getContent();

    expect($body)->toContain('المتميز')
        ->and($body)->not->toContain('\u06');
});

it('sends an Arabic validation message as UTF-8 text', function (): void {
    $body = (string) $this->postJson('/api/v1/auth/login', [])->assertStatus(422)->getContent();

    expect($body)->toMatch('/[\x{0600}-\x{06FF}]/u')
        ->and($body)->not->toContain('\u06');
});

it('keeps the line and paragraph separators escaped', function (): void {
    $body = (string) response()->json(['t' => "أ\u{2028}ب\u{2029}"])->getContent();

    expect($body)->toBe('{"t":"أ\u2028ب\u2029"}');
});
