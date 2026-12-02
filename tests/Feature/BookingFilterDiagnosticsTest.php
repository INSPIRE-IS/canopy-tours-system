<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Log;

it('logs only validated filter metadata from staff with booking access when diagnostics are enabled', function () {
    $team = Team::create(['name' => 'Diagnostic test site']);
    $staff = User::withoutEvents(fn () => User::factory()->create([
        'surname' => 'Example',
        'team_id' => $team->id,
    ]));
    $role = Role::firstOrCreate(['name' => 'Booking staff']);
    $staff->roles()->attach($role);
    $url = route('admin.bookings.filter-diagnostics');
    $snapshot = [
        'view_mode' => 'day',
        'selected_date' => '2026-12-03',
        'range_start' => null,
        'range_end' => null,
        'service_id' => 0,
        'cleared_service_id' => 10,
        'search_active' => false,
        'include_inactive' => false,
        'server_includes_inactive' => false,
        'show_empty_slots' => false,
        'received_rows' => 3,
        'before_service_filter' => 3,
        'after_service_filter' => 3,
        'matching_rows' => 2,
    ];
    $label = 'Admin bookings filter diagnostic';
    Log::spy();

    $this->postJson($url, $snapshot)->assertUnauthorized();
    $this->actingAs($staff)->postJson($url, $snapshot)->assertForbidden();
    $role->permissions()->attach(Permission::firstOrCreate(['name' => 'bookings_access']));

    config(['diagnostics.booking_filter_logging_enabled' => false]);
    $this->postJson($url, $snapshot)->assertNoContent();
    Log::shouldNotHaveReceived('info', [$label, Mockery::any()]);

    config(['diagnostics.booking_filter_logging_enabled' => true]);
    $this->postJson($url, array_replace($snapshot, ['selected_date' => 'invalid']))
        ->assertUnprocessable()->assertJsonValidationErrors('selected_date');
    $this->postJson($url, $snapshot + ['search_text' => 'private@example.test', 'user_id' => 999])
        ->assertNoContent();

    Log::shouldHaveReceived('info')->with($label, [
        'user_id' => $staff->id,
        'team_id' => $team->id,
        ...$snapshot,
    ])->once();
});
