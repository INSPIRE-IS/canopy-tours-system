<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\GatewayConfig;
use App\Services\PayfastService;
use App\Support\BuildsPayfastCheckout;
use DOMDocument;
use DOMXPath;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class CheckPayfastCheckout extends Command
{
    use BuildsPayfastCheckout;

    protected $signature = 'payfast:check-checkout
        {--team= : Site ID}
        {--reference= : Existing booking reference for this site}';

    // php artisan payfast:check-checkout --team=3 --reference=REF-R4HGPR

    protected $description = 'Compare the current booking checkout form with site and dashboard credentials without submitting a payment';

    public function handle(PayfastService $payfast): int
    {
        $input = Validator::make($this->options(), [
            'team' => ['required', 'integer', 'min:1'],
            'reference' => ['required', 'regex:/\A[A-Za-z0-9-]{1,100}\z/'],
        ]);
        if ($input->fails()) {
            $this->error($input->errors()->first());

            return self::INVALID;
        }

        ['team' => $teamId, 'reference' => $reference] = $input->validated();
        $booking = Booking::withTrashed()->where('team_id', $teamId)->where('reference', $reference)->first();
        if (! $booking) {
            $this->error('Booking not found for that site.');

            return self::FAILURE;
        }

        $this->info("Site {$teamId} | {$reference} | Current settings only; no request sent to PayFast.");
        $config = $this->resolvePayfastConfig((int) $teamId);
        $this->line('Settings source: ' . match ($config['source']) {
            'team' => 'site',
            'default' => 'shared default',
            default => 'environment',
        });
        $this->line('Mode: ' . ($config['is_sandbox'] ? 'sandbox' : 'live'));

        if (! $config['enabled']) {
            $this->error('Checkout disabled or missing credentials. No form generated.');

            return self::FAILURE;
        }

        // Only render the form. The real redirect also creates analytics context and writes a submit event.
        $data = $this->buildPayfastBookingData($booking, $config, $payfast, null);
        $html = view('payfast.redirect', ['payfastUrl' => $config['endpoint_url'], 'data' => $data])->render();
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//form[@id="payfast-form"]');
        if ($forms->length !== 1 || strtolower($forms->item(0)->getAttribute('method')) !== 'post') {
            $this->error('Expected one PayFast checkout POST form.');

            return self::FAILURE;
        }

        $endpoint = $forms->item(0)->getAttribute('action');
        $expected = $config['is_sandbox'] ? 'https://sandbox.payfast.co.za/eng/process' : 'https://www.payfast.co.za/eng/process';
        if ($endpoint !== $expected) {
            $this->error('Unexpected checkout destination for this mode. Check the PayFast endpoint configuration.');

            return self::FAILURE;
        }
        $this->line('Checkout destination: ' . $expected);

        $site = GatewayConfig::where('team_id', $teamId)
            ->whereHas('gateway', fn($query) => $query->where('name', 'PayFast'))
            ->first();
        $stored = $site?->config ?? [];
        $matches = true;
        $submitted = [];
        $fields = ['merchant_id' => 'Merchant ID', 'merchant_key' => 'Merchant Key'];
        foreach ($fields as $field => $label) {
            $inputs = $xpath->query('.//input[@name="' . $field . '"]', $forms->item(0));
            if ($inputs->length !== 1 || trim($inputs->item(0)->getAttribute('value')) === '') {
                $this->error("Missing, blank or duplicate {$label} in the checkout form.");

                return self::FAILURE;
            }
            $submitted[$field] = $inputs->item(0)->getAttribute('value');
            $result = match (true) {
                blank($stored[$field] ?? null) => 'NOT SET',
                hash_equals((string) $stored[$field], $submitted[$field]) => 'MATCH',
                default => 'MISMATCH',
            };
            $this->line("{$label} vs site: {$result}");
            $matches = $matches && $result === 'MATCH';
        }

        if (! $this->input->isInteractive()) {
            $this->warn('Dashboard comparison skipped. Run interactively to compare both values.');

            return self::INVALID;
        }

        $this->line('Enter the values from the matching PayFast dashboard. Input is hidden.');
        foreach ($fields as $field => $label) {
            try {
                $expectedValue = $this->secret("Dashboard {$label}", false);
            } catch (RuntimeException) {
                $this->error('Hidden input unavailable. Use an interactive terminal.');

                return self::FAILURE;
            }
            if (blank($expectedValue)) {
                $this->error('Dashboard comparison incomplete. Both values are required.');

                return self::INVALID;
            }
            $match = hash_equals($submitted[$field], (string) $expectedValue);
            $this->line("{$label} vs dashboard: " . ($match ? 'MATCH' : 'MISMATCH'));
            $matches = $matches && $match;
        }

        return $matches ? self::SUCCESS : self::FAILURE;
    }
}
