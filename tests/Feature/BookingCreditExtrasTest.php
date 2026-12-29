<?php

use App\Exports\Reports\PaymentsReportExport;
use App\Models\Booking;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use App\Services\RendererService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Mail::fake();
    $teamId = DB::table('teams')->insertGetId(['name' => 'Credit test']);
    $roleId = DB::table('roles')->insertGetId(['name' => 'Cashier']);
    $permissionId = DB::table('permissions')->insertGetId(['name' => 'booking_payments_create']);
    DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
    $userId = DB::table('users')->insertGetId([
        'name' => 'Credit', 'surname' => 'Tester', 'email' => 'credit@example.test',
        'email_verified_at' => now(), 'password' => bcrypt('password'), 'team_id' => $teamId,
    ]);
    DB::table('role_user')->insert(['user_id' => $userId, 'role_id' => $roleId]);
    $this->actingAs(User::findOrFail($userId));

    DB::table('type_bookings')->insert(['id' => 1, 'name' => 'Standard']);
    DB::table('status_payments')->insert([['id' => 1, 'name' => 'Pending'], ['id' => 2, 'name' => 'Paid']]);
    $serviceId = DB::table('services')->insertGetId(['name' => 'Test Canopy Tour', 'capacity' => 8, 'team_id' => $teamId]);
    $seasonId = DB::table('seasons')->insertGetId([
        'name' => 'Test Season', 'start_date' => '2032-01-01', 'end_date' => '2032-12-31',
        'rake_rate_adult' => 600, 'rake_rate_child' => 795, 'rake_rate_guide' => 0, 'service_id' => $serviceId, 'team_id' => $teamId,
    ]);
    $inventoryId = DB::table('inventories')->insertGetId(['service_id' => $serviceId, 'season_id' => $seasonId, 'team_id' => $teamId]);
    DB::table('type_pay_options')->insert(['id' => 2, 'name' => 'Pay Online']);
    DB::table('type_payments')->insert(['id' => 3, 'name' => 'Credit Card']);
    $vatLookupId = DB::table('lookups')->insertGetId(['name' => 'VAT', 'slug' => 'vat', 'team_id' => $teamId]);
    $lookupId = DB::table('lookup_items')->insertGetId([
        'name' => 'VAT 15%',
        'slug' => 'vat_rate',
        'rate' => 15,
        'multiplier' => 1.15,
        'effective_from' => '2020-01-01',
        'is_default' => true,
        'is_active' => true,
        'team_id' => $teamId,
        'lookup_id' => $vatLookupId,
    ]);

    $customerId = DB::table('customers')->insertGetId(['full_name' => 'Guest']);
    $bookingId = DB::table('bookings')->insertGetId([
        'lead_name' => 'Guest', 'reference' => 'REF-CREDIT', 'team_id' => $teamId,
        'customer_id' => $customerId, 'type_booking_id' => 1, 'status_payment_id' => 2,
        'grand_tot_due' => 1200, 'tot_paid' => 2400,
    ]);
    $bookingItemId = DB::table('booking_items')->insertGetId([
        'booking_id' => $bookingId, 'service_id' => $serviceId, 'season_id' => $seasonId, 'inventory_id' => $inventoryId,
        'pax_adults' => 2, 'pax_children' => 0, 'team_id' => $teamId,
    ]);
    DB::table('booking_fees')->insert(['booking_item_id' => $bookingItemId, 'tot_paid' => 2400, 'tot_amount' => 1200, 'team_id' => $teamId]);
    $this->extraId = DB::table('booking_extras')->insertGetId([
        'booking_id' => $bookingId, 'team_id' => $teamId, 'type' => 'custom',
        'name' => 'Combo tour special', 'quantity' => 2, 'unit_price' => 600, 'total_amount' => 1200,
        'exclude_from_franchise_fees' => true,
    ]);
    $gatewayId = DB::table('gateways')->insertGetId(['name' => 'PayFast']);
    $this->receiptId = DB::table('booking_payments')->insertGetId([
        'booking_id' => $bookingId, 'team_id' => $teamId, 'reference' => 'REF-CREDIT',
        'gateway_id' => $gatewayId, 'status_payment_id' => 2, 'type_pay_option_id' => 2, 'type_payment_id' => 3,
        'lookup_item_id' => $lookupId, 'vat' => 15, 'ex_vat_amount' => 2086.96, 'vat_amount' => 313.04,
        'payment_date' => now()->toDateString(), 'additional_amount' => 0,
        'meta' => json_encode(['pf_payment_id' => 'original']),
    ]);
    $this->booking = Booking::findOrFail($bookingId);
    $this->url = route('admin.booking-payments.apply-credit', $bookingId);
    $this->payload = ['extra_id' => $this->extraId, 'amount_cents' => 120000, 'receipt_id' => $this->receiptId];
});

it('moves existing payment credit to the named extra only once without new cash', function () {
    $item = $this->booking->booking_items()->firstOrFail();
    $invoice = (new Invoice)->forceFill(['invoice_number' => 'INV-TEST', 'invoice_date' => now()]);
    $invoice->setRelation('items', collect([(new InvoiceItem)->forceFill([
        'price_adult' => 1200, 'pax_adults' => 2, 'service_id' => $item->service_id, 'season_id' => $item->season_id,
    ])]));
    $invoiceTotals = function () use ($invoice) {
        $booking = $this->booking->fresh();
        $data = app(RendererService::class)->invoice($booking, $booking->customer, $invoice);

        return [$data['vat_amount'], $data['amount_paid'], $data['balance_due']];
    };
    expect($invoiceTotals())->toEqual([2400, 2400, 0]);
    $original = DB::table('booking_payments')->first();
    $page = route('admin.booking-payments.create', $this->booking);
    $this->get($page)->assertOk()->assertInertia(fn (AssertableInertia $view) => $view
        ->where("credit_options.{$this->extraId}.amount_cents", 120000));
    $this->post($this->url, $this->payload)->assertSessionHasNoErrors()->assertRedirect($page);
    $this->postJson($this->url, $this->payload)->assertUnprocessable();
    expect(DB::table('booking_payments')->find($this->receiptId))->toEqual($original);
    $this->assertDatabaseCount('booking_payments', 2);
    $this->assertDatabaseHas('bookings', ['id' => $this->booking->id, 'tot_paid' => 1200, 'grand_tot_due' => 1200, 'status_payment_id' => 2]);
    $this->assertDatabaseHas('booking_fees', ['tot_paid' => 1200, 'tot_amount' => 1200]);
    $this->assertDatabaseHas('booking_payments', [
        'ex_vat_amount' => -1043.48, 'vat_amount' => -156.52, 'additional_amount' => 1200,
        'updated_by_id' => auth()->id(), 'team_id' => $this->booking->team_id,
    ]);
    $this->assertDatabaseHas('booking_extra_payment_allocations', [
        'booking_extra_id' => $this->extraId, 'amount' => 1200, 'allocation_type' => 'credit',
    ]);
    $this->assertDatabaseHas('audit_logs', [
        'description' => 'Booking credit applied to extra', 'subject_id' => $this->booking->id, 'user_id' => auth()->id(),
    ]);
    $this->get($page)->assertOk()->assertInertia(fn (AssertableInertia $view) => $view
        ->where('credit_options', [])->where('pending_extras_total', 0)
        ->where('booking_refundable_amount', 1200)->where('additional_refundable_amount', 1200)
        ->where('payment_history.0.status', 'allocated')->where('payment_history.0.amount', 0));
    $report = new PaymentsReportExport($this->booking->team_id, null, null, null, null);
    $rows = $report->query()->orderBy('id')->get()->map(fn ($payment) => $report->map($payment));
    expect($rows->last()[7])->toBe('Credit allocation')
        ->and($rows->last()[11])->toBe('-1200.00')
        ->and($rows->last()[12])->toBe('1200.00')
        ->and($rows->last()[13])->toBe('0.00')
        ->and($rows->sum(13))->toEqual(2400);
    expect($invoiceTotals())->toEqual([2400, 2400, 0]);
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
});

it('keeps surplus credit and caps each movement at the outstanding amount of the selected extra', function () {
    DB::table('booking_extras')->where('id', $this->extraId)->update(['total_amount' => 800, 'unit_price' => 400]);
    $secondId = DB::table('booking_extras')->insertGetId([
        'booking_id' => $this->booking->id, 'team_id' => $this->booking->team_id, 'type' => 'custom',
        'name' => 'Second extra', 'quantity' => 1, 'unit_price' => 600, 'total_amount' => 600,
    ]);
    $this->postJson($this->url, $this->payload)->assertUnprocessable();
    $this->post($this->url, ['amount_cents' => 80000] + $this->payload)->assertSessionHasNoErrors()->assertRedirect();
    expect((float) $this->booking->fresh()->tot_paid)->toBe(1600.0);
    $this->post($this->url, ['extra_id' => $secondId, 'amount_cents' => 40000] + $this->payload)->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('booking_extra_payment_allocations', ['booking_extra_id' => $this->extraId, 'amount' => 800]);
    $this->assertDatabaseHas('booking_extra_payment_allocations', ['booking_extra_id' => $secondId, 'amount' => 400]);
    $this->assertDatabaseHas('booking_fees', ['tot_paid' => 1200]);
    expect((float) $this->booking->fresh()->tot_paid)->toBe(1200.0);
    $this->get(route('admin.booking-payments.create', $this->booking))->assertInertia(fn (AssertableInertia $view) => $view
        ->where('pending_extras_total', 200)->where('credit_options', []));
});

it('rejects stale, foreign or unsupported credit without changing any balance', function (string $case) {
    match ($case) {
        'no credit' => $this->booking->update(['grand_tot_due' => 2400]),
        'foreign extra' => DB::table('booking_extras')->where('id', $this->extraId)->update(['team_id' => null]),
        'no receipt' => DB::table('booking_payments')->where('id', $this->receiptId)->update(['deleted_at' => now()]),
        'legacy extra payment' => DB::table('booking_payments')->where('id', $this->receiptId)->update(['additional_amount' => 500]),
        'changed receipt' => $this->payload['receipt_id']++,
        'wrong amount' => $this->payload['amount_cents'] = 120001,
        'expired' => $this->booking->update(['payment_window_expired_at' => now(), 'status_payment_id' => 1]),
    };
    $this->postJson($this->url, $this->payload)->assertUnprocessable()->assertJsonValidationErrors('extra_id');
    $this->assertDatabaseCount('booking_payments', 1);
    $this->assertDatabaseCount('booking_extra_payment_allocations', 0);
    expect((float) $this->booking->fresh()->tot_paid)->toBe(2400.0);
})->with(['no credit', 'foreign extra', 'no receipt', 'legacy extra payment', 'changed receipt', 'wrong amount', 'expired']);

it('enforces site and payment permission on direct requests', function () {
    $otherTeam = DB::table('teams')->insertGetId(['name' => 'Another site']);
    $this->actingAs(auth()->user()->setAttribute('team_id', $otherTeam));
    $this->postJson($this->url, $this->payload)->assertForbidden();
    $readOnlyId = DB::table('users')->insertGetId([
        'name' => 'Read', 'surname' => 'Only', 'email' => 'view-only@example.test',
        'team_id' => $this->booking->team_id, 'email_verified_at' => now(), 'password' => bcrypt('password'),
    ]);
    $this->actingAs(User::findOrFail($readOnlyId));
    $this->postJson($this->url, $this->payload)->assertForbidden();
    $this->assertDatabaseCount('booking_payments', 1);
    $this->assertDatabaseCount('booking_extra_payment_allocations', 0);
});

it('keeps the extra refundable through the normal refund flow without reopening the tour', function () {
    $this->post($this->url, $this->payload)->assertSessionHasNoErrors()->assertRedirect();
    $this->post(route('admin.booking-payments.refund', $this->booking), [
        'refund_type' => 'additional', 'refund_amount' => 300, 'refund_note' => 'Part of combo cancelled',
    ])->assertSessionHasNoErrors()->assertSessionHas('success');
    $this->assertDatabaseHas('booking_extra_payment_allocations', [
        'booking_extra_id' => $this->extraId, 'amount' => -300, 'allocation_type' => 'refund',
    ]);
    $this->get(route('admin.booking-payments.create', $this->booking))->assertInertia(fn (AssertableInertia $view) => $view
        ->where('booking_refundable_amount', 1200)->where('additional_refundable_amount', 900)
        ->where('pending_extras_total', 300)->where('credit_options', []));
});

it('rolls back the split if the credit audit cannot be saved', function () {
    DB::listen(function ($query) {
        if (str_contains($query->sql, 'audit_logs') && in_array('Booking credit applied to extra', $query->bindings, true)) {
            throw new RuntimeException('Simulated audit failure');
        }
    });
    $this->withoutExceptionHandling();
    expect(fn () => $this->post($this->url, $this->payload))->toThrow(RuntimeException::class, 'Simulated audit failure');
    $this->assertDatabaseCount('booking_payments', 1);
    $this->assertDatabaseCount('booking_extra_payment_allocations', 0);
    $this->assertDatabaseHas('booking_fees', ['tot_paid' => 2400]);
    expect((float) $this->booking->fresh()->tot_paid)->toBe(2400.0);
});
