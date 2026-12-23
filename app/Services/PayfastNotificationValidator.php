<?php

namespace App\Services;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class PayfastNotificationValidator
{
    /** @return array{outcome: string, reason: string, http_status: ?int} */
    public function confirm(array $payload, bool $sandbox): array
    {
        unset($payload['signature']);
        $fields = [];
        foreach ($payload as $name => $value) {
            if ($value !== null && ! is_scalar($value)) {
                return ['outcome' => 'rejected', 'reason' => 'invalid_payload_shape', 'http_status' => null];
            }

            $fields[$name] = (string) $value;
        }

        $url = $sandbox ? 'https://sandbox.payfast.co.za/eng/query/validate' : 'https://www.payfast.co.za/eng/query/validate';

        try {
            $response = Http::withOptions(['allow_redirects' => false])
                ->connectTimeout(2)->timeout(5)
                ->withBody(http_build_query($fields, '', '&', PHP_QUERY_RFC1738), 'application/x-www-form-urlencoded')
                ->post($url);
        } catch (ConnectionException $exception) {
            $cause = $exception->getPrevious();
            $timedOut = $cause instanceof ConnectException
                && (int) ($cause->getHandlerContext()['errno'] ?? 0) === 28;

            return [
                'outcome' => 'unavailable',
                'reason' => $timedOut ? 'timeout' : 'connection_error',
                'http_status' => null,
            ];
        }

        if (! $response->successful()) {
            return ['outcome' => 'unavailable', 'reason' => 'http_error', 'http_status' => $response->status()];
        }

        [$outcome, $reason] = match (trim($response->body())) {
            'VALID' => ['confirmed', 'payfast_valid'],
            'INVALID' => ['rejected', 'payfast_invalid'],
            default => ['unavailable', 'unexpected_response'],
        };

        return ['outcome' => $outcome, 'reason' => $reason, 'http_status' => $response->status()];
    }
}
