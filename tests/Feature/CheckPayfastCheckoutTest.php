<?php

use App\Models\Booking;
use App\Models\Gateway;
use App\Models\GatewayConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
    config(['payfast.merchant_id' => null, 'payfast.merchant_key' => null]);
    $this->site = DB::table('teams')->insertGetId(['name' => 'Checkout test']);
    $this->booking = Booking::create([
        'team_id' => $this->site,
        'reference' => 'REF-CHECK',
        'lead_name' => 'Private guest',
        'grand_tot_due' => 895,
        'tot_paid' => 0,
    ]);
    $this->checkoutOptions = ['--team' => $this->site, '--reference' => $this->booking->reference];
    $this->gateway = Gateway::firstOrCreate(['name' => 'PayFast']);
    $this->settings = [
        'gateway_id' => $this->gateway->id,
        'team_id' => $this->site,
        'is_enabled' => true,
        'is_sandbox' => false,
        'config' => ['merchant_id' => '10000100', 'merchant_key' => 'dummy&test-key', 'passphrase' => 'dummy-only'],
    ];
});

afterEach(fn () => Http::assertNothingSent());

it('keeps the actual signed checkout handoff and its submit log intact', function () {
    DB::table('status_payments')->insert(['id' => 1, 'name' => 'Pending']);
    $this->booking->update(['status_payment_id' => 1]);
    GatewayConfig::create($this->settings);
    $url = URL::temporarySignedRoute('front.payment.payfast.booking.signed', now()->addMinutes(5), [
        'booking' => $this->booking->id,
    ]);
    $response = $this->get($url)->assertOk()->assertViewIs('payfast.redirect');
    $data = $response->viewData('data');
    expect($data['amount'])->toBe('895.00')
        ->and($data['merchant_key'])->toBe('dummy&test-key')
        ->and($data['signature'])->not->toBeEmpty();
    $this->assertDatabaseHas('payment_gateway_logs', [
        'event' => 'submit', 'booking_id' => $this->booking->id, 'm_payment_id' => $data['m_payment_id'],
    ]);
});

it('checks the rendered form without sending credentials, writing records or exposing values', function (string $state) {
    GatewayConfig::create($this->settings);
    if ($state === 'paid') {
        DB::table('status_payments')->insert(['id' => 2, 'name' => 'Paid']);
        $this->booking->update(['status_payment_id' => 2, 'tot_paid' => 895]);
    } elseif ($state === 'expired') {
        $this->booking->update(['payment_window_expired_at' => now()->subDay()]);
    }

    DB::enableQueryLog();
    $this->artisan('payfast:check-checkout', $this->checkoutOptions)
        ->expectsOutput('Settings source: site')
        ->expectsOutput('Mode: live')
        ->expectsOutput('Checkout destination: https://www.payfast.co.za/eng/process')
        ->expectsOutput('Merchant ID vs site: MATCH')
        ->expectsOutput('Merchant Key vs site: MATCH')
        ->expectsQuestion('Dashboard Merchant ID', '10000100')
        ->expectsQuestion('Dashboard Merchant Key', 'dummy&test-key')
        ->expectsOutput('Merchant ID vs dashboard: MATCH')
        ->expectsOutput('Merchant Key vs dashboard: MATCH')
        ->doesntExpectOutputToContain('dummy&test-key')
        ->doesntExpectOutputToContain('10000100')
        ->doesntExpectOutputToContain('dummy-only')
        ->doesntExpectOutputToContain('Private guest')
        ->assertSuccessful();

    foreach (DB::getQueryLog() as $query) {
        expect(strtolower(ltrim($query['query'])))->toStartWith('select');
    }
    $this->assertDatabaseCount('payment_gateway_logs', 0);
    $this->assertDatabaseCount('booking_payments', 0);
})->with(['pending', 'paid', 'expired']);

it('reports a dashboard mismatch without printing either key', function () {
    GatewayConfig::create(array_replace($this->settings, ['is_sandbox' => true]));
    $this->artisan('payfast:check-checkout', $this->checkoutOptions)
        ->expectsOutput('Mode: sandbox')
        ->expectsOutput('Checkout destination: https://sandbox.payfast.co.za/eng/process')
        ->expectsQuestion('Dashboard Merchant ID', '10000100')
        ->expectsQuestion('Dashboard Merchant Key', 'wrong-test-value')
        ->expectsOutput('Merchant Key vs dashboard: MISMATCH')
        ->doesntExpectOutputToContain('wrong-test-value')
        ->doesntExpectOutputToContain('dummy&test-key')
        ->assertFailed();
});

it('identifies shared credentials and never reports a site match for them', function () {
    GatewayConfig::create(array_replace($this->settings, ['team_id' => null]));
    $this->artisan('payfast:check-checkout', $this->checkoutOptions)
        ->expectsOutput('Settings source: shared default')
        ->expectsOutput('Merchant Key vs site: NOT SET')
        ->expectsQuestion('Dashboard Merchant ID', '10000100')
        ->expectsQuestion('Dashboard Merchant Key', 'dummy&test-key')
        ->expectsOutput('Merchant Key vs dashboard: MATCH')
        ->assertFailed();
});

it('does not mistake an environment key for a saved site key', function () {
    config(['payfast.merchant_key' => 'env-only-key']);
    $settings = $this->settings;
    unset($settings['config']['merchant_key']);
    GatewayConfig::create($settings);

    $this->artisan('payfast:check-checkout', $this->checkoutOptions)
        ->expectsOutput('Merchant Key vs site: NOT SET')
        ->expectsQuestion('Dashboard Merchant ID', '10000100')
        ->expectsQuestion('Dashboard Merchant Key', 'env-only-key')
        ->expectsOutput('Merchant Key vs dashboard: MATCH')
        ->assertFailed();
});

it('does not inspect a booking at another site', function () {
    $this->artisan('payfast:check-checkout', array_replace($this->checkoutOptions, ['--team' => $this->site + 1]))
        ->expectsOutput('Booking not found for that site.')
        ->assertFailed();
});

it('does not generate a form when checkout is disabled', function () {
    GatewayConfig::create(array_replace($this->settings, ['is_enabled' => false]));
    $this->artisan('payfast:check-checkout', $this->checkoutOptions)
        ->expectsOutput('Checkout disabled or missing credentials. No form generated.')
        ->assertFailed();
});

it('refuses an unexpected payment destination without disclosing the URL', function () {
    config(['payfast.live_url' => 'https://example.test/invalid']);
    GatewayConfig::create($this->settings);
    $this->artisan('payfast:check-checkout', $this->checkoutOptions)
        ->expectsOutput('Unexpected checkout destination for this mode. Check the PayFast endpoint configuration.')
        ->doesntExpectOutputToContain('example.test')
        ->assertFailed();
});
