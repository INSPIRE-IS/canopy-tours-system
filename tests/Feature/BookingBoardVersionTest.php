<?php

use App\Models\Booking;
use App\Models\BookingNote;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Services\BookingBoardVersion;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

it('checks only the authorised board and returns the same version as its initial and partial loads', function () {
    $team = Team::create(['name' => 'Current board']);
    $other = Team::create(['name' => 'Other board']);
    $staff = User::withoutEvents(fn () => User::factory()->create(['surname' => 'Example', 'team_id' => $team->id]));
    $role = Role::firstOrCreate(['name' => 'Board staff']);
    $staff->roles()->attach($role);
    $url = route('admin.bookings.board-version', ['team_id' => $other->id]);

    $this->getJson($url)->assertUnauthorized();
    $this->actingAs($staff)->getJson($url)->assertForbidden();
    $role->permissions()->attach(Permission::firstOrCreate(['name' => 'bookings_access']));
    BookingBoardVersion::changed($other->id);
    $this->getJson($url)->assertOk()->assertExactJson(['version' => '0']);
    $initial = $this->get(route('admin.bookings.index'));
    $initial->assertInertia(fn (AssertableInertia $page) => $page
        ->where('bookingBoardVersion', '0'));

    BookingBoardVersion::changed($team->id);
    $version = BookingBoardVersion::current($team->id);
    $response = $this->getJson($url)->assertOk()->assertExactJson(['version' => $version]);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $this->get(route('admin.bookings.index'), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $initial->viewData('page')['version'],
        'X-Inertia-Partial-Component' => 'Admin/Bookings/Index',
        'X-Inertia-Partial-Data' => 'bookings,bookingBoardVersion,bookingsRefreshedAt',
    ])->assertOk()->assertJsonPath('props.bookingBoardVersion', $version);
});

it('writes once per site in one transaction and does not leak a rollback to the next transaction', function () {
    $team = Team::create(['name' => 'A']);
    $other = Team::create(['name' => 'B']);
    $current = fn () => BookingBoardVersion::current($team->id);
    expect($current())->toBe('0');

    DB::beginTransaction();
    BookingBoardVersion::changed($team->id);
    $first = $current();
    BookingBoardVersion::changed($team->id);
    BookingBoardVersion::changed($other->id);
    expect($current())->not->toBe('0')->toBe($first)
        ->and(BookingBoardVersion::current($other->id))->not->toBe('0');
    DB::rollBack();
    expect($current())->toBe('0');

    DB::transaction(fn () => BookingBoardVersion::changed($team->id));
    expect($current())->not->toBe('0')->not->toBe($first);
    $second = $current();
    DB::transaction(fn () => BookingBoardVersion::changed($team->id));
    expect($current())->not->toBe($second);
});

it('tracks model edits, notes, cancellation and restoration without a signed-in user', function () {
    $team = Team::create(['name' => 'Booking site']);
    DB::table('type_bookings')->insert(['id' => 1, 'name' => 'Standard']);
    DB::table('status_payments')->insert(['id' => 1, 'name' => 'Pending']);
    $bookingId = DB::table('bookings')->insertGetId([
        'lead_name' => 'REF-BOARD',
        'type_booking_id' => 1,
        'status_payment_id' => 1,
        'tot_paid' => 0,
        'grand_tot_due' => 895 * 1,
        'reference' => 'REF-BOARD',
        'team_id' => $team->id,
        'created_at' => now()->subHours(4),
        'updated_at' => now()->subHours(4),
    ]);
    $serviceId = DB::table('services')->insertGetId([
        'name' => 'Board service',
        'capacity' => 8,
        'team_id' => $team->id,
    ]);
    $seasonId = DB::table('seasons')->insertGetId([
        'name' => '2032 board season',
        'start_date' => '2032-01-01',
        'end_date' => '2032-12-31',
        'rake_rate_adult' => 895,
        'rake_rate_child' => 795,
        'rake_rate_guide' => 0,
        'service_id' => $serviceId,
        'team_id' => $team->id,
    ]);
    $inventoryId = DB::table('inventories')->insertGetId([
        'service_id' => $serviceId,
        'season_id' => $seasonId,
        'team_id' => $team->id,
    ]);
    $itemId = DB::table('booking_items')->insertGetId([
        'booking_id' => $bookingId, 'team_id' => $team->id, 'service_id' => $serviceId,
        'season_id' => $seasonId, 'inventory_id' => $inventoryId, 'pax_adults' => 1,
    ]);
    $guest = \App\Models\Customer::create(['full_name' => 'Guest']);
    $guest->bookingItems()->attach($itemId, ['team_id' => $team->id, 'is_lead' => true]);
    $booking = Booking::findOrFail($bookingId);
    $current = fn () => BookingBoardVersion::current($team->id);
    $change = function (Closure $operation) use ($current) {
        $before = $current();
        DB::transaction($operation);
        expect($current())->not->toBe($before);
    };
    $change(fn () => $booking->update(['lead_name' => 'Changed name']));
    $change(fn () => $guest->update(['full_name' => 'Updated guest']));
    $change(fn () => BookingNote::create(['booking_item_id' => $itemId, 'booking_id' => $booking->id, 'type' => 'booking_note', 'note' => 'Changed note']));
    $change(fn () => $booking->delete());
    $change(fn () => $booking->restore());
    $before = $current();
    DB::transaction(fn () => $booking->save());
    expect($current())->toBe($before);
});
