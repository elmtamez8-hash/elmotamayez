<?php

declare(strict_types=1);

use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/*
| `/admin/users` opens sorted by `created_at DESC`, and `users` had no index on
| it — every load sorted every account on the platform to show ten.
*/

it('opens the account list in index order, never sorting the table', function (): void {
    User::factory()->count(3)->create();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['is_super_admin' => true]));

    $plans = sqlitePlansOn('users', fn () => Livewire::test(ListUsers::class)->assertOk());

    expect(array_filter($plans, fn (string $plan): bool => str_contains($plan, 'users_created_at_index')))->not->toBeEmpty();

    foreach ($plans as $plan) {
        expect($plan)->not->toContain('USE TEMP B-TREE FOR ORDER BY');
    }
});

it('drops the index on rollback and adds it back on migrate, idempotently', function (): void {
    $migration = require app_path('Modules/Identity/Database/Migrations/2026_12_10_000200_index_users_by_created_at.php');

    expect(Schema::hasIndex('users', 'users_created_at_index'))->toBeTrue();

    $migration->down();
    $migration->down();
    expect(Schema::hasIndex('users', 'users_created_at_index'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Schema::hasIndex('users', 'users_created_at_index'))->toBeTrue();
});
