<?php

namespace App\Jobs;

use App\Http\Controllers\Front\PaymentController;
use App\Models\Booking;
use App\Services\PayfastNotificationValidator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VerifyPayfastBookingPayment implements ShouldQueue, ShouldBeUnique, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;
    public int $backoff = 300;
    public int $uniqueFor = 3600;

    public function __construct(
        private readonly int $bookingId,
        private readonly ?int $gatewayId,
        private readonly array $payload,
        private readonly bool $sandbox,
        private readonly ?string $sourceIp,
    ) {
        $this->onConnection('database')->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->bookingId . ':' . $this->payload['m_payment_id'] . ':' . $this->payload['pf_payment_id'];
    }

    public function handle(PayfastNotificationValidator $validator, PaymentController $payments): void
    {
        $booking = Booking::find($this->bookingId);
        if (! $booking || (int) $booking->status_payment_id === 2) {
            return;
        }

        $attempt = $this->attempts();
        $startedAt = hrtime(true);
        $verification = $validator->confirm($this->payload, $this->sandbox);
        $this->recordDiagnostics([
            'team_id' => $booking->team_id,
            'booking_id' => $booking->id,
            'gateway_id' => $this->gatewayId,
            'checkout_reference' => $this->payload['m_payment_id'],
            'payfast_payment_id' => $this->payload['pf_payment_id'],
            'sandbox' => $this->sandbox,
            'attempt' => $attempt,
            'max_attempts' => $this->tries,
            'outcome' => $verification['outcome'],
            'reason' => $verification['reason'],
            'http_status' => $verification['http_status'],
            'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
            'created_at' => now(),
        ]);

        $retry = $payments->recordQueuedPayfastVerification(
            $booking, $this->gatewayId, $this->payload, $this->sandbox, $this->sourceIp,
            $verification['outcome'], $attempt >= $this->tries
        );

        if ($retry) {
            $this->release($this->backoff);
        }
    }

    private function recordDiagnostics(array $diagnostics): void
    {
        try {
            DB::table('payfast_verification_attempts')->insert($diagnostics);
        } catch (QueryException) {
            // Diagnostics storage must not interrupt payment verification or retries.
            Log::warning('Could not store PayFast verification diagnostics', [
                'booking_id' => $this->bookingId,
            ]);
        }
    }
}
