<?php

use App\Http\Controllers\Admin\BookingsController;
use App\Models\Inventory;
use App\Models\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('resolves the selected inventory slot by ID and only accepts active date overrides', function () {
    $inventory = Inventory::create();
    $other = Inventory::create();
    $override = $inventory->inventory_time_slots()->create(['start_time' => '13:00:00', 'is_override_only' => true]);
    $base = $inventory->inventory_time_slots()->create(['start_time' => '13:00:00', 'is_override_only' => false]);
    $foreign = $other->inventory_time_slots()->create(['start_time' => '13:00:00', 'is_override_only' => false]);
    $inventory->inventory_slot_ranges()->create([
        'time_slot_id' => $override->id,
        'start_date' => '2026-11-07',
        'end_date' => '2026-11-07',
        'internal_only' => true,
    ]);
    $deletedRange = $inventory->inventory_slot_ranges()->create([
        'time_slot_id' => $override->id,
        'start_date' => '2026-12-12',
        'end_date' => '2026-12-12',
    ]);
    $deletedRange->delete();

    expect($inventory->resolveCreateBookingSlot('2026-12-10', '13:00', $base->id)?->id)->toBe($base->id)
        ->and($inventory->resolveCreateBookingSlot('2026-12-10', '13:00')?->id)->toBe($base->id)
        ->and($inventory->resolveCreateBookingSlot('2026-12-10', '13:00', $override->id))->toBeNull()
        ->and($inventory->resolveCreateBookingSlot('2026-12-12', '13:00', $override->id))->toBeNull()
        ->and($inventory->resolveCreateBookingSlot('2026-11-07', '13:00', $override->id)?->id)->toBe($override->id)
        ->and($inventory->resolveCreateBookingSlot('2026-11-07', '13:00')?->id)->toBe($override->id)
        ->and($inventory->resolveCreateBookingSlot('2026-12-10', '13:00', $foreign->id))->toBeNull()
        ->and($inventory->resolveCreateBookingSlot('2026-12-10', '13:30', $base->id))->toBeNull();
});

it('counts existing pax at the same time under the older slot ID on Create Booking', function () {
    $team = DB::table('teams')->insertGetId(['name' => 'Slot test site']);
    $service = Service::create(['name' => '2 LINE', 'team_id' => $team, 'capacity' => 8]);
    $season = DB::table('seasons')->insertGetId([
        'name' => 'Slot test season', 'service_id' => $service->id,
        'start_date' => '2026-08-01', 'end_date' => '2027-02-28',
        'rake_rate_adult' => 100, 'rake_rate_child' => 100, 'rake_rate_guide' => 0,
    ]);
    $inventory = Inventory::create(['service_id' => $service->id, 'season_id' => $season]);
    $old = $inventory->inventory_time_slots()->create(['start_time' => '13:00:00', 'is_override_only' => true]);
    $regular = $inventory->inventory_time_slots()->create(['start_time' => '13:00:00', 'is_override_only' => false]);
    $customer = DB::table('customers')->insertGetId(['full_name' => 'Slot test guest']);
    $type = DB::table('type_bookings')->insertGetId(['name' => 'Test booking']);
    $status = DB::table('status_payments')->insertGetId(['name' => 'Test payment']);
    $booking = DB::table('bookings')->insertGetId([
        'lead_name' => 'Slot test guest', 'reference' => 'REF-SLOT-TEST',
        'customer_id' => $customer, 'team_id' => $team,
        'type_booking_id' => $type, 'status_payment_id' => $status,
        'tot_paid' => 0, 'grand_tot_due' => 600,
    ]);
    $item = DB::table('booking_items')->insertGetId([
        'booking_id' => $booking, 'service_id' => $service->id,
        'inventory_id' => $inventory->id, 'team_id' => $team, 'season_id' => $season,
    ]);
    $detail = DB::table('booking_details')->insertGetId(['booking_item_id' => $item]);
    DB::table('booking_inventories')->insert([
        'booking_item_id' => $item, 'booking_detail_id' => $detail,
        'inventory_time_slot_id' => $old->id, 'date' => '2026-12-10', 'pax' => 6,
    ]);

    $controller = app(BookingsController::class);
    $checkCapacity = new ReflectionMethod($controller, 'validateSlotCapacity');
    $checkCapacity->invoke($controller, $service, '2026-12-10', $regular->id, 2, $team, null, true);
    expect(fn () => $checkCapacity->invoke($controller, $service, '2026-12-10', $regular->id, 3, $team, null, true))
        ->toThrow(ValidationException::class, 'Available capacity: 2');
});
