<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Gateway;
use App\Models\GatewayConfig;
use App\Services\PayfastService;

trait BuildsPayfastCheckout
{
    private function resolvePayfastConfig(?int $teamId): array
    {
        $config = config('payfast');
        $enabled = !empty($config['merchant_id']) && !empty($config['merchant_key']);
        $source = 'env';
        $staffEmailConfigured = false;

        $gateway = Gateway::where('name', 'PayFast')->first();
        if ($gateway) {
            $gatewayConfig = null;
            if ($teamId) {
                $gatewayConfig = GatewayConfig::where('gateway_id', $gateway->id)
                    ->where('team_id', $teamId)
                    ->first();
            }

            if (! $gatewayConfig) {
                $gatewayConfig = GatewayConfig::where('gateway_id', $gateway->id)
                    ->whereNull('team_id')
                    ->first();
            }

            if ($gatewayConfig) {
                $gatewayData = is_array($gatewayConfig->config) ? $gatewayConfig->config : [];
                $staffEmailConfigured = $gatewayConfig->team_id !== null
                    && filled($gatewayData['staff_notification_email'] ?? null);
                $config = array_merge($config, $gatewayData);
                // Once a DB gateway row exists, it owns passphrase state.
                // Blank means "this PayFast account has no passphrase" and must
                // not fall back to PAYFAST_PASSPHRASE from .env.
                $config['passphrase'] = $gatewayData['passphrase'] ?? '';
                // DB gateway config must also own callback URLs. Otherwise an old
                // local/staging PAYFAST_RETURN_URL can leak into a live team config.
                $config['return_url'] = $gatewayData['return_url'] ?? null;
                $config['cancel_url'] = $gatewayData['cancel_url'] ?? null;
                $config['notify_url'] = $gatewayData['notify_url'] ?? null;
                $config['is_sandbox'] = (bool) $gatewayConfig->is_sandbox;
                $enabled = (bool) $gatewayConfig->is_enabled;
                $source = $gatewayConfig->team_id ? 'team' : 'default';
            }
        }

        $config['enabled'] = $enabled && !empty($config['merchant_id']) && !empty($config['merchant_key']);
        $config['endpoint_url'] = $config['is_sandbox'] ? $config['sandbox_url'] : $config['live_url'];
        $config['source'] = $source;
        $config['staff_email_configured'] = $staffEmailConfigured;

        return $config;
    }

    private function buildPayfastBookingData(Booking $booking, array $config, PayfastService $payfast, ?Customer $customer): array
    {
        $data = $this->buildPayfastData([
            'm_payment_id' => 'booking-' . $booking->id . '-' . now('Africa/Johannesburg')->format('YmdHis'),
            'amount' => $booking->grand_tot_due,
            'item_name' => 'Booking ' . ($booking->reference ?? $booking->id),
            'name_first' => $booking->lead_name ?? ($customer?->full_name ?? ''),
            'email_address' => $customer?->email_address,
            'custom_int1' => $booking->id,
            'custom_str1' => 'booking',
            'custom_str2' => $booking->reference,
        ], $config);

        $data = $this->normalizePayfastData($data);
        $passphrase = $this->payfastPassphrase($config);
        $data['signature'] = $payfast->generateSignature($data, $passphrase);

        return $data;
    }

    private function payfastPassphrase(array $config): ?string
    {
        $passphrase = trim((string) ($config['passphrase'] ?? ''));

        return $passphrase === '' ? null : $passphrase;
    }

    private function normalizePayfastData(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = trim($value);
            }
        }

        return $data;
    }

    private function buildPayfastData(array $base, array $config): array
    {
        $returnUrl = $config['return_url'] ?: route('front.payment.payfast.return');
        $cancelUrl = $config['cancel_url'] ?: route('front.payment.payfast.cancel');
        $notifyUrl = $config['notify_url'] ?: route('front.payment.payfast.notify');

        $data = [
            'merchant_id' => $config['merchant_id'],
            'merchant_key' => $config['merchant_key'],
            'return_url' => $returnUrl,
            'cancel_url' => $cancelUrl,
            'notify_url' => $notifyUrl,
        ];

        if (array_key_exists('amount', $base)) {
            $base['amount'] = $this->formatPayfastAmount($base['amount']);
        }

        $merged = array_merge($data, $base);

        return $this->orderPayfastCheckoutData(array_filter(
            $merged,
            fn($value) => $value !== null && $value !== ''
        ));
    }

    private function orderPayfastCheckoutData(array $data): array
    {
        // PayFast checkout signatures are order-sensitive and must follow
        // the checkout form attribute order, not alphabetical API ordering.
        $orderedKeys = [
            'merchant_id',
            'merchant_key',
            'return_url',
            'cancel_url',
            'notify_url',
            'fica_idnumber',
            'name_first',
            'name_last',
            'email_address',
            'cell_number',
            'm_payment_id',
            'amount',
            'item_name',
            'item_description',
            'custom_int1',
            'custom_int2',
            'custom_int3',
            'custom_int4',
            'custom_int5',
            'custom_str1',
            'custom_str2',
            'custom_str3',
            'custom_str4',
            'custom_str5',
            'email_confirmation',
            'confirmation_address',
            'payment_method',
        ];

        $ordered = [];
        foreach ($orderedKeys as $key) {
            if (array_key_exists($key, $data)) {
                $ordered[$key] = $data[$key];
            }
        }

        foreach ($data as $key => $value) {
            if (! array_key_exists($key, $ordered)) {
                $ordered[$key] = $value;
            }
        }

        return $ordered;
    }

    private function formatPayfastAmount($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }
}
