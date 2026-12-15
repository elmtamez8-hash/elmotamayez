<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Enums\OrderKind;
use App\Modules\Payments\Models\Order;
use Database\Seeders\RolesAndPermissionsSeeder;
use Laravel\Sanctum\Sanctum;

/*
| The student dashboard's «آخر الطلبات» card shows three orders, and used to
| fetch a full page of fifteen — each row serialised with its signed receipt
| link — to throw twelve away. It asks for `per_page=3` now; the orders screen
| keeps its fifteen, and nobody may ask for more than fifty or fewer than one.
*/
beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    [$this->workspace] = $this->createWorkspaceWithOwner();

    $this->buyer = User::factory()->create();

    foreach (range(1, 60) as $index) {
        Order::create([
            'workspace_id' => $this->workspace->getKey(),
            'user_id' => $this->buyer->getKey(),
            'kind' => OrderKind::Subscription,
            'amount_minor' => 1_000 + $index,
            'currency' => 'QAR',
            'provider' => 'manual',
            'status' => 'pending',
        ]);
    }

    Sanctum::actingAs($this->buyer);
});

it('sends the page size a reader asks for', function (): void {
    $this->getJson('/api/v1/orders?per_page=3')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.per_page', 3)
        ->assertJsonPath('meta.total', 60);
});

it('keeps fifteen as the page size when none is asked for', function (): void {
    $this->getJson('/api/v1/orders')
        ->assertOk()
        ->assertJsonCount(15, 'data')
        ->assertJsonPath('meta.per_page', 15);
});

it('clamps the page size between one and fifty', function (): void {
    $this->getJson('/api/v1/orders?per_page=500')
        ->assertOk()
        ->assertJsonCount(50, 'data')
        ->assertJsonPath('meta.per_page', 50);

    $this->getJson('/api/v1/orders?per_page=0')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.per_page', 1);
});
