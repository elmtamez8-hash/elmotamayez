<?php

declare(strict_types=1);

use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\User;
use App\Modules\Payments\Filament\Resources\CouponResource\Pages\EditCoupon;
use App\Modules\Payments\Models\Coupon;
use App\Modules\Payments\Models\Order;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
| The panel printed UTC under no label: an order sent at 00:31 in Qatar was
| listed on the day before, and a coupon typed to end at 23:59 lasted until 02:59.
*/
beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('shows a stored moment on the reader\'s own clock', function (?string $zone, string $shown): void {
    $order = new Order;
    $order->forceFill([
        'workspace_id' => $this->createWorkspaceWithOwner()[0]->getKey(), 'user_id' => User::factory()->create()->getKey(),
        'amount_minor' => 30_000, 'currency' => 'QAR', 'kind' => 'credits', 'status' => 'pending',
        'provider' => 'manual', 'created_at' => '2026-12-26 21:31:00',
    ])->save();
    $this->actingAs(User::factory()->create(['is_super_admin' => true, 'timezone' => $zone]));

    Livewire::test(ListOrders::class)->assertTableColumnFormattedStateSet('created_at', $shown, $order);
})->with([
    'no zone: the platform\'s' => [null, '2026-12-27 00:31'],
    'a chosen zone' => ['Africa/Cairo', '2026-12-26 23:31'],
]);

it('stores a typed time as the instant the officer meant', function (): void {
    $coupon = Coupon::factory()->percent(10)->create(['ends_at' => null]);
    $this->actingAs(User::factory()->create(['is_super_admin' => true]));
    $page = fn () => Livewire::test(EditCoupon::class, ['record' => $coupon->getRouteKey()]);

    $page()->fillForm(['ends_at' => '2027-01-31 23:59'])->call('save')->assertHasNoFormErrors();
    expect($coupon->refresh()->ends_at?->toDateTimeString())->toBe('2027-01-31 20:59:00');

    // Opened again and saved untouched, it must not drift by the offset.
    $page()->call('save')->assertHasNoFormErrors();
    expect($coupon->refresh()->ends_at?->toDateTimeString())->toBe('2027-01-31 20:59:00');
});
