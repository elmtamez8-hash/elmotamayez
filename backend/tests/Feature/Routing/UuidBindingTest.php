<?php

declare(strict_types=1);

use App\Models\User;

/*
| MySQL reads `id = '41c0…'` as `id = 41`, so a uuid that begins with another
| row's id opened that row. SQLite compares the whole string, so the first test
| bites on MySQL only (nightly.yml) and the second holds the rule everywhere.
*/

it('resolves a uuid that begins with another row\'s id to its own row', function (): void {
    $other = User::factory()->create();
    $target = User::factory()->create();
    // `a` pads: an `e` would read as an exponent.
    $target->forceFill([
        'uuid' => str_pad((string) $other->getKey(), 8, 'a').'-0000-4000-8000-000000000000',
    ])->save();

    expect((new User)->resolveRouteBinding($target->uuid)?->getKey())->toBe($target->getKey());
});

it('asks the primary key only for a value that is all digits', function (): void {
    $user = User::factory()->create();

    $sql = fn (mixed $value): string => (new User)->resolveRouteBindingQuery(User::query(), $value)->toSql();

    expect($sql('41c0aaaa-0000-4000-8000-000000000000'))->not->toContain('"id"')->not->toContain('`id`')
        ->and((new User)->resolveRouteBinding($user->getKey())?->getKey())->toBe($user->getKey())
        ->and((new User)->resolveRouteBinding((string) $user->getKey())?->getKey())->toBe($user->getKey());
});
