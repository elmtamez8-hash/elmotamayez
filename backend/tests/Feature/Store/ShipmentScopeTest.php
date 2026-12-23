<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Payments\Models\Order;
use App\Modules\Store\Actions\FulfilStorePurchase;
use App\Modules\Store\Actions\PurchaseStoreItem;
use App\Modules\Store\Data\PurchaseData;
use App\Modules\Store\Models\Shipment;
use App\Modules\Store\Models\StoreItem;
use App\Modules\Tenancy\Support\Roles;
use Laravel\Sanctum\Sanctum;

/*
| A parcel carries a buyer's name, phone and home address, so the queue follows
| the product: a teacher packs what THEIR courses sold, the owner packs it all.
*/

function paidParcel(?Course $course): Shipment
{
    $item = StoreItem::factory()->physical(stock: 3)->create([
        'workspace_id' => test()->workspace->getKey(),
        'course_id' => $course?->getKey(),
    ]);

    $purchase = app(PurchaseStoreItem::class)->handle(User::factory()->create(), PurchaseData::fromArray([
        'item_uuid' => $item->uuid,
        'recipient_name' => 'نورة',
        'phone' => '+97455512345',
        'address_line' => 'الدوحة',
    ]));
    app(FulfilStorePurchase::class)->handle(Order::query()->whereKey($purchase->order_id)->firstOrFail());

    return Shipment::query()->withoutWorkspaceScope()->where('store_order_id', $purchase->getKey())->sole();
}

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->teacher = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $course = fn (User $by): Course => Course::factory()->create([
        'workspace_id' => $this->workspace->getKey(),
        'created_by' => $by->getKey(),
    ]);

    $this->own = paidParcel($course($this->teacher));
    $this->colleagues = paidParcel($course($this->owner));
    $this->academys = paidParcel(null);
});

it('lists a teacher the parcels of their own courses only', function (): void {
    $this->setCurrentWorkspace($this->workspace, $this->teacher);
    Sanctum::actingAs($this->teacher);

    $this->getJson('/api/v1/store/shipments')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.uuid', $this->own->uuid)
        ->assertJsonPath('data.0.phone', '+97455512345');
});

it('lets a teacher move their own parcel and hides a colleague\'s', function (): void {
    $this->setCurrentWorkspace($this->workspace, $this->teacher);
    Sanctum::actingAs($this->teacher);
    $move = fn (Shipment $parcel) => $this->patchJson("/api/v1/store/shipments/{$parcel->uuid}", ['status' => 'packed']);

    $move($this->own)->assertOk();
    $move($this->colleagues)->assertNotFound();
    $move($this->academys)->assertNotFound();
});

it('lists the owner every parcel', function (): void {
    Sanctum::actingAs($this->owner);

    $this->getJson('/api/v1/store/shipments')->assertOk()->assertJsonPath('meta.total', 3);
});
