import React from 'react';
import { router } from '@inertiajs/react';
import ConfirmModal from '@/Components/ConfirmModal';

const siteTime = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Africa/Johannesburg', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
});

export default function BookingPaymentWindow({ paymentWindow }) {
    if (!paymentWindow) return null;
    if (paymentWindow.staff_managed) {
        return <span className="block text-xs font-medium text-blue-700">Staff managed - No auto-expiry</span>;
    }

    const deadline = new Date(paymentWindow.expires_at);
    return (
        <time className="block text-xs font-medium text-orange-700" dateTime={paymentWindow.expires_at}>
            {deadline.getTime() <= Date.now() ? 'Expiry due' : 'Expires'} {siteTime.format(deadline)} SAST
        </time>
    );
}

export function ConfirmEftHold({ booking, onClose }) {
    return (
        <ConfirmModal
            title="Hold for EFT?"
            message={`Stop automatic expiry for ${booking.reference}? This does not record a payment. The spaces stay reserved until staff record payment or cancel the booking.`}
            confirmText="Hold for EFT"
            cancelText="Keep timer"
            onConfirm={() => router.post(route('admin.bookings.hold-for-eft', booking.id), {}, { preserveScroll: true })}
            onClose={onClose}
        />
    );
}
