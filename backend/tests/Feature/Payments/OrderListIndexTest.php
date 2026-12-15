<?php

declare(strict_types=1);

use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\User;
use App\Modules\Payments\Enums\OrderKind;
use App\Modules\Payments\Models\Order;
use App\Modules\Tenancy\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Every order list pages by `created_at DESC`: the officer's platform-wide one
| (`/orders` with view-all + approve, and `/admin/orders`) with no WHERE at all,
| a teacher's one inside their workspace. No index led with `created_at`, nor
| followed `workspace_id` with it, so each page sorted the whole set it read.
*/

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();

    foreach (range(1, 3) as $i) {
        Order::query()->withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->getKey(),
            'user_id' => User::factory()->create()->getKey(),
            'kind' => OrderKind::Course,
            'amount_minor' => 1000,
            'currency' => 'EGP',
            'provider' => 'manual',
            'status' => 'pending',
        ]);
    }
});

/**
 * The paginator's count and the page itself, each through the given index.
 *
 * @param  list<string>  $plans
 */
function expectOrderListThrough(array $plans, string $index): void
{
    expect($plans)->toHaveCount(2);

    foreach ($plans as $plan) {
        expect($plan)->toContain('INDEX '.$index)
            ->not->toContain('USE TEMP B-TREE FOR ORDER BY');
    }
}

it('pages the officer\'s platform-wide list in index order, never sorting the table', function (): void {
    Sanctum::actingAs(makePlatformStaff(Roles::FINANCE_ADMIN));

    $plans = sqlitePlansOn('orders', function (): void {
        $this->getJson('/api/v1/orders')->assertOk()->assertJsonCount(3, 'data');
    });

    expectOrderListThrough($plans, 'orders_created_at_index');
});

it('pages a teacher\'s list inside their workspace in index order', function (): void {
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    Sanctum::actingAs($this->owner);

    $plans = sqlitePlansOn('orders', function (): void {
        $this->getJson('/api/v1/orders')->assertOk()->assertJsonCount(3, 'data');
    });

    expectOrderListThrough($plans, 'orders_workspace_created_index');
});

it('opens the admin order list in index order', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['is_super_admin' => true]));

    $plans = sqlitePlansOn('orders', fn () => Livewire::test(ListOrders::class)->assertOk());

    expectOrderListThrough($plans, 'orders_created_at_index');
});

it('drops both indexes on rollback and adds them back on migrate, idempotently', function (): void {
    $migration = require app_path('Modules/Payments/Database/Migrations/2026_12_10_000200_index_orders_by_created_at.php');

    foreach (['orders_created_at_index', 'orders_workspace_created_index'] as $index) {
        expect(Schema::hasIndex('orders', $index))->toBeTrue();
    }

    $migration->down();
    $migration->down();

    foreach (['orders_created_at_index', 'orders_workspace_created_index'] as $index) {
        expect(Schema::hasIndex('orders', $index))->toBeFalse();
    }

    $migration->up();
    $migration->up();

    foreach (['orders_created_at_index', 'orders_workspace_created_index'] as $index) {
        expect(Schema::hasIndex('orders', $index))->toBeTrue();
    }
});
