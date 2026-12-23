<?php

use App\Models\Booking;
use App\Models\Gateway;
use App\Models\GatewayConfig;
use App\Models\GatewayLog;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('refuses to reconcile outside production', function () {
    Http::fake();

    $this->artisan('payfast:reconcile')
        ->expectsOutput('This read-only command is restricted to APP_ENV=production.')
        ->assertExitCode(1);

    $this->app->instance('env', 'production');
    $this->artisan('payfast:reconcile')
        ->expectsOutput('This read-only command is restricted to APP_ENV=production.')
        ->assertExitCode(1);

    Http::assertNothingSent();
});

function allowPayfastReconciliationInTest(): void
{
    app()->instance('env', 'production');
    config(['app.env' => 'production']);
}

function payfastReconciliationFixture(bool $sandbox = false): array
{
    $teamId = DB::table('teams')->insertGetId(['name' => 'Reconciliation Site']);
    $booking = Booking::create([
        'team_id' => $teamId,
        'lead_name' => 'Test Guest',
        'reference' => 'REF-RECON',
        'grand_tot_due' => 895,
        'tot_paid' => 0,
    ]);
    $gateway = Gateway::create(['name' => 'PayFast']);
    GatewayConfig::create([
        'gateway_id' => $gateway->id,
        'team_id' => $teamId,
        'is_sandbox' => $sandbox,
        'is_enabled' => true,
        'config' => ['merchant_id' => '10000100', 'passphrase' => 'test only passphrase'],
    ]);
    GatewayLog::create([
        'event' => 'submit',
        'gateway_id' => $gateway->id,
        'booking_id' => $booking->id,
        'team_id' => $teamId,
        'm_payment_id' => 'booking-test-attempt',
        'amount_gross' => 895,
    ]);

    return [
        '--team' => $teamId, '--reference' => 'REF-RECON', '--from' => '2026-12-17', '--to' => '2026-12-18',
    ];
}

it('matches only the original checkout reference and leaves the booking unchanged', function () {
    $options = payfastReconciliationFixture();
    allowPayfastReconciliationInTest();
    $csv = "Date,Type,Sign,Currency,Gross,M Payment ID,PF Payment ID,Name\n"
        . "2026-12-17 12:00:00,FUNDS_RECEIVED,CREDIT,ZAR,895.00,booking-other-attempt,123456,Other Guest\n"
        . "2026-12-17 12:00:01,FUNDS_RECEIVED,CREDIT,ZAR,895.00,booking-test-attempt,789123,Test Guest\n";
    Http::fake(['https://api.payfast.co.za/transactions/history*' => Http::response(['response' => $csv])]);

    $this->artisan('payfast:reconcile', $options)
        ->expectsTable(['PayFast date', 'Checkout reference', 'PayFast ID', 'Currency', 'Gross', 'Checkout amount', 'Result'], [
            ['2026-12-17 12:00:01', 'booking-test-attempt', '789123', 'ZAR', '895.00', '895.00', 'Matched funds received'],
        ])->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request['from'] === '2026-12-17'
        && $request->hasHeader('merchant-id', '10000100')
        && $request->hasHeader('signature')
        && ! $request->hasHeader('passphrase'));
    $this->assertDatabaseHas('bookings', ['reference' => 'REF-RECON', 'tot_paid' => 0]);
    $this->assertDatabaseCount('booking_payments', 0);
});

it('distinguishes no matching funds from an unavailable history', function () {
    $options = payfastReconciliationFixture();
    allowPayfastReconciliationInTest();
    Http::fakeSequence()
        ->push(['response' => "Date,Type,Sign,Currency,Gross,M Payment ID,PF Payment ID\n"])
        ->push(['message' => 'Access denied'], 401)
        ->push(['message' => 'Access denied']);

    $this->artisan('payfast:reconcile', $options)
        ->expectsOutput('Not found: no funds-received entry matched an original checkout reference in this period.')
        ->assertSuccessful();
    $this->artisan('payfast:reconcile', $options)
        ->expectsOutput('Unable to verify: PayFast transaction history returned HTTP 401.')
        ->assertExitCode(1);
    $this->artisan('payfast:reconcile', $options)
        ->expectsOutput('Unable to verify: PayFast returned an unrecognised transaction history response.')
        ->assertExitCode(1);
});

it('refuses to use sandbox credentials for a production lookup', function () {
    $options = payfastReconciliationFixture(sandbox: true);
    allowPayfastReconciliationInTest();
    Http::fake();

    $this->artisan('payfast:reconcile', $options)
        ->expectsOutput('Unable to verify: no request was sent to PayFast.')
        ->expectsOutput('- The site PayFast gateway is not set to live mode.')
        ->assertExitCode(1);
    Http::assertNothingSent();
});

it('reports which site credentials are missing without exposing their values', function () {
    $options = payfastReconciliationFixture();
    GatewayConfig::where('team_id', $options['--team'])->firstOrFail()
        ->update(['config' => ['merchant_id' => 'invalid-id', 'passphrase' => '']]);
    allowPayfastReconciliationInTest();
    Http::fake();

    $this->artisan('payfast:reconcile', $options)
        ->expectsOutput('Unable to verify: no request was sent to PayFast.')
        ->expectsOutput('- The site Merchant ID is missing or is not exactly eight digits.')
        ->expectsOutput('- The site PayFast Passphrase is blank.')
        ->doesntExpectOutputToContain('invalid-id')
        ->assertExitCode(1);
    Http::assertNothingSent();
});

it('does not fall back to a shared gateway or environment credentials', function () {
    $options = payfastReconciliationFixture();
    GatewayConfig::where('team_id', $options['--team'])->update(['team_id' => null]);
    allowPayfastReconciliationInTest();
    config([
        'payfast.merchant_id' => '10000101',
        'payfast.passphrase' => 'unused test passphrase',
        'payfast.is_sandbox' => false,
    ]);
    Http::fake();

    $this->artisan('payfast:reconcile', $options)
        ->expectsOutput('Unable to verify: this site has no PayFast gateway configuration.')
        ->assertExitCode(1);
    Http::assertNothingSent();
});
