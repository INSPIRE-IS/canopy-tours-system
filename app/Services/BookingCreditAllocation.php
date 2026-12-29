<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingExtra;
use App\Models\BookingExtraPaymentAllocation;
use App\Models\BookingPayment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingCreditAllocation
{
    // Quote in cents. A booking balance alone is not proof of a receipt (e.g. prepaid vouchers).
    public function options(Booking $booking, Collection $payments): array
    {
        $due = $this->cents($booking->grand_tot_due);
        $paid = $this->cents($booking->tot_paid);
        if ($booking->trashed() || ($booking->payment_window_expired_at && (int) $booking->status_payment_id !== 2)
            || $due < 0 || $paid <= $due || $payments->isEmpty() || $booking->booking_extras->isEmpty()) {
            return [];
        }

        $received = 0;
        $additional = 0;
        $receipt = null;
        foreach ($payments as $payment) {
            if ((int) $payment->team_id !== (int) $booking->team_id) {
                return [];
            }
            $net = $this->cents($payment->ex_vat_amount);
            $tax = $this->cents($payment->vat_amount);
            // Older rows can contain a gross amount instead of a VAT portion.
            if (($net > 0 && ($tax < 0 || $tax >= $net)) || ($net <= 0 && $tax > 0)) {
                return [];
            }
            // Payments arrive newest first. Never invent a tender or VAT split across receipts.
            if ($net > 0 && $receipt === null) {
                $receipt = $payment;
            }
            $received += $net + $tax;
            $additional += $this->cents($payment->additional_amount);
        }

        // Do not guess which extra a legacy, unallocated additional payment covered.
        $allocated = $booking->booking_extras->sum(
            fn (BookingExtra $extra) => $this->cents($extra->payment_allocations->sum('amount'))
        );
        if (!$receipt || $received !== $paid || $additional !== $allocated || $allocated < 0) {
            return [];
        }

        $receiptGross = $this->cents($receipt->ex_vat_amount) + $this->cents($receipt->vat_amount);
        $options = [];
        foreach ($booking->booking_extras as $extra) {
            $used = $this->cents($extra->payment_allocations->sum('amount'));
            $amount = min($paid - $due, $this->cents($extra->total_amount) - $used);
            if ($amount > 0 && $amount <= $receiptGross && $used >= 0 && (int) $extra->team_id === (int) $booking->team_id) {
                $options[$extra->id] = [
                    'extra_id' => $extra->id,
                    'amount_cents' => $amount,
                    'receipt_id' => $receipt->id,
                ];
            }
        }

        return $options;
    }

    public function apply(Booking $booking, int $extraId, int $amountCents, int $receiptId): void
    {
        DB::transaction(function () use ($booking, $extraId, $amountCents, $receiptId) {
            $booking = Booking::where('team_id', $booking->team_id)->lockForUpdate()->findOrFail($booking->id);
            $booking->load('booking_extras.payment_allocations', 'booking_items.booking_fees');
            $payments = $booking->booking_payments()->latest('id')->get();
            $option = $this->options($booking, $payments)[$extraId] ?? null;
            if (!$option || $option['amount_cents'] !== $amountCents || $option['receipt_id'] !== $receiptId) {
                throw ValidationException::withMessages([
                    'extra_id' => 'The credit or unpaid extra has changed. Reload the payment page and check the balance.',
                ]);
            }

            $extra = $booking->booking_extras->find($extraId);
            $source = $payments->find($receiptId);
            // Preserve the original receipt's VAT split. The two gross entries must net to zero.
            $net = $this->cents($source->ex_vat_amount);
            $gross = $net + $this->cents($source->vat_amount);
            $netMoved = (int) round($amountCents * $net / $gross);
            $amount = $amountCents / 100;
            $note = 'R'.number_format($amount, 2).' booking credit applied to '.($extra->name ?: 'extra #'.$extra->id);
            $payment = BookingPayment::create([
                'booking_id' => $booking->id,
                'team_id' => $booking->team_id,
                'type_pay_option_id' => $source->type_pay_option_id,
                'type_payment_id' => $source->type_payment_id,
                'gateway_id' => $source->gateway_id,
                'lookup_item_id' => $source->lookup_item_id,
                'vat' => $source->vat,
                'status_payment_id' => $booking->status_payment_id,
                'payment_date' => now()->toDateString(),
                'ex_vat_amount' => -$netMoved / 100,
                'vat_amount' => -($amountCents - $netMoved) / 100,
                'additional_amount' => $amount,
                'additional_payment_note' => $note,
                'reference' => $booking->reference,
                'note' => $note,
                'updated_by_id' => auth()->id(),
                'meta' => json_encode(['credit_to_extras' => true, 'source_payment_id' => $source->id]),
            ]);
            BookingExtraPaymentAllocation::create([
                'booking_id' => $booking->id,
                'booking_extra_id' => $extra->id,
                'booking_payment_id' => $payment->id,
                'amount' => $amount,
                'allocation_type' => 'credit',
                'note' => $note,
                'team_id' => $booking->team_id,
            ]);

            // Only the booking portion changes. Invoice paid includes both portions already.
            $balance = $this->cents($booking->tot_paid) - $amountCents;
            $booking->update(['tot_paid' => $balance / 100]);
            foreach ($booking->booking_items as $item) {
                foreach ($item->booking_fees as $fee) {
                    $paid = min($balance, $this->cents($fee->tot_amount));
                    $fee->update(['tot_paid' => $paid / 100]);
                    $balance -= $paid;
                }
            }

            AuditLog::create([
                'description' => 'Booking credit applied to extra',
                'subject_id' => $booking->id,
                'subject_type' => Booking::class,
                'user_id' => auth()->id(),
                'properties' => json_encode([
                    'payment_id' => $payment->id,
                    'source_payment_id' => $source->id,
                    'booking_extra_id' => $extra->id,
                    'amount' => $amount,
                    'total_received' => 0,
                ]),
                'host' => request()->ip(),
            ]);
        });
    }

    private function cents($value): int
    {
        return (int) round((float) $value * 100);
    }
}
