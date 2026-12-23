<?php

namespace App\Jobs;

use App\Models\Booking;
use App\Models\Email;
use App\Models\GatewayConfig;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendPayfastStaffNotification implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(
        private readonly int $bookingId,
        private readonly int $gatewayId,
        private readonly ?string $reviewReason,
        private readonly bool $includeExpired = false,
    ) {
    }

    public function handle(): void
    {
        $review = $this->reviewReason !== null;
        $kind = $review ? 'review' : 'confirmed';

        try {
            Cache::lock("payfast-staff-mail:{$this->bookingId}:{$kind}", 120)->get(function () use ($review) {
                $booking = Booking::with('booking_items.booking_inventory.inventory_time_slot')->find($this->bookingId);
                if (! $booking || ($review
                    ? ((int) $booking->status_payment_id !== 1 || (! $this->includeExpired && $booking->payment_window_expired_at !== null))
                    : (int) $booking->status_payment_id !== 2)) {
                    return;
                }

                $gatewayConfig = GatewayConfig::where('gateway_id', $this->gatewayId)
                    ->where('team_id', $booking->team_id)
                    ->first();
                $recipient = $gatewayConfig?->config['staff_notification_email'] ?? null;
                if (! $recipient) {
                    return;
                }

                $subject = ($review ? 'PayFast review needed - ' : 'PayFast payment confirmed - ') . $booking->reference;
                $email = Email::firstOrNew([
                    'auditable_type' => Booking::class,
                    'auditable_id' => $booking->id,
                    'team_id' => $booking->team_id,
                    'subject' => $subject,
                ]);
                if ($email->sent) {
                    return;
                }

                $lines = ["Booking: {$booking->reference}"];
                if ($review) {
                    $now = now('Africa/Johannesburg');
                    $slots = $booking->booking_items->pluck('booking_inventory')->filter()->filter(function ($slot) use ($now) {
                        $date = $slot->getRawOriginal('date');
                        $time = $slot->inventory_time_slot?->start_time;

                        return $date && ($date > $now->toDateString()
                            || ($date === $now->toDateString() && (! $time || $time > $now->format('H:i:s'))));
                    });
                    if ($slots->isEmpty() && ! $this->includeExpired) {
                        return;
                    }

                    $lines[] = $this->reviewReason . ' The system did not confirm this payment.';
                    if ($booking->payment_window_expired_at !== null) {
                        $lines[] = 'The booking payment window has already expired.';
                    } else {
                        foreach ($slots as $slot) {
                            $time = $slot->inventory_time_slot?->start_time;
                            $lines[] = trim($slot->getRawOriginal('date') . ' ' . substr($time ?? '', 0, 5))
                                . " - {$slot->pax} spaces reserved";
                        }
                    }
                    $lines[] = $this->includeExpired && ($slots->isEmpty() || $booking->payment_window_expired_at !== null)
                        ? 'Check the transaction in PayFast before contacting the guest or changing the booking.'
                        : 'Check PayFast before contacting the guest or releasing the slot. If you confirm no payment was received, you can cancel the booking in admin to free the spaces.';
                    $lines[] = 'This alert does not mean the guest did anything wrong.';
                } else {
                    $payment = $booking->booking_payments()->where('gateway_id', $this->gatewayId)->first();
                    $meta = json_decode($payment?->meta ?? '', true);
                    $paymentId = $meta['payfast']['pf_payment_id'] ?? null;
                    $lines[] = 'The booking was marked paid: ZAR ' . number_format((float) $booking->tot_paid, 2);
                    if ($paymentId) {
                        $lines[] = "PayFast payment ID: {$paymentId}";
                    }
                }

                $lines[] = 'Open booking: ' . rtrim(config('app.url'), '/')
                    . route('admin.bookings.add', ['booking' => $booking->id], false);
                $body = implode("\n\n", $lines);
                $email->fill([
                    'sender' => config('mail.from.address'),
                    'receiver' => $recipient,
                    'body' => $body,
                    'sent' => false,
                ])->save();

                Mail::raw($body, fn ($message) => $message->to($recipient)->subject($subject));
                $email->update(['sent' => true, 'sent_at' => now()]);
            });
        } catch (Throwable $e) {
            Log::warning('PayFast staff email failed', [
                'booking_id' => $this->bookingId,
                'kind' => $kind,
                'exception' => $e::class,
            ]);
        }
    }
}
