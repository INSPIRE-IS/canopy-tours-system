import ConfirmModal from '@/Components/ConfirmModal';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { icons } from '../../../icons';
import CustomInputText from '@/Components/CustomInputText';
import BlueButton from '@/Components/BlueButton';
import CustomCheckbox from '@/Components/CustomCheckbox';
import CustomTextarea from '@/Components/CustomTextarea';
import Modal from '@/Components/Modal';
import OutlineButton from '@/Components/OutlineButton';
import { useToast } from "@/Context/ToastContext";
import CancelledBookingBanner from '@/Components/CancelledBookingBanner';
// import { useRoute } from 'ziggy-js';
// import { Ziggy } from '@/ziggy'; // the generated file

export default function Dashboard({ auth, booking, payment_history = [], booking_refundable_amount = 0, additional_refundable_amount = 0, booking_extras = [], credit_options = {}, pending_extras_total = 0, pending_extras_note = '', lookups, mode, gateways, status_payments, type_pay_options, type_payments, updated_bies, users }) {
    console.log("auth", auth);
    const { props } = usePage();
    const { flash } = props;
    const { showToast } = useToast();
    // console.log("type_pay_options", type_pay_options);
    // console.log("type_payments", type_payments);
    const payOptionList = Array.isArray(type_pay_options) ? type_pay_options : [];
    const paymentMethodList = Array.isArray(type_payments) ? type_payments : [];

    // We currently keep certain legacy/unused options seeded in the DB, but hide them in the admin UI.
    // This avoids breaking existing records while keeping the payment screen simple.
    const hiddenPayOptionSlugs = new Set(['split_payments']);
    const hiddenPaymentMethodSlugs = new Set(['cheque', 'debit_card', 'masterpass', 'paypal', 'snapscan', 'zapper', 'voucher']);

    const visiblePayOptions = payOptionList.filter((option) => {
        const slug = (option.slug || '').toLowerCase();
        return !hiddenPayOptionSlugs.has(slug);
    });

    const visiblePaymentMethods = paymentMethodList.filter((method) => {
        const slug = (method.slug || '').toLowerCase();
        return !hiddenPaymentMethodSlugs.has(slug);
    });

    const lookupList = Array.isArray(lookups) ? lookups : [];
    const vatLookup = lookupList.find(l => l.slug === 'vat_rate') || {};
    const vatRate = Number(vatLookup.rate || 0);
    const vatMultiplier = Number(vatLookup.multiplier || (1 + vatRate));
    const paymentHistory = Array.isArray(payment_history) ? payment_history : [];
    const bookingExtrasList = Array.isArray(booking_extras) ? booking_extras : [];
    const bookingItems = Array.isArray(booking?.booking_items) ? booking.booking_items : [];
    const isPaymentExpiredBooking = Boolean(booking?.payment_window_expired_at && Number(booking?.status_payment_id) !== 2);
    const isCancelledBooking = Boolean(booking?.deleted_at || isPaymentExpiredBooking);
    const formatMoney = (value) => `R${Number(value || 0).toFixed(2)}`;
    const formatDate = (value) => {
        if (!value) return '-';
        const dateOnly = String(value).split(' ')[0];
        return dateOnly || '-';
    };
    const formatTime = (item) => {
        const rawTime = item?.booking_inventory?.inventory_time_slot?.start_time;
        return rawTime ? String(rawTime).slice(0, 5) : '-';
    };
    const activityTotal = (item) => Number(item?.booking_fee?.tot_amount ?? 0);
    const calculateVatFields = (total) => {
        const paymentTotal = Number(total || 0);
        const exVat = vatMultiplier > 0 ? paymentTotal / vatMultiplier : paymentTotal;
        const vatAmount = paymentTotal - exVat;

        return {
            vat: vatRate.toFixed(2),
            vat_amount: vatAmount.toFixed(2),
        };
    };
    const balanceAmount = Number(booking.grand_tot_due || 0) - Number(booking.tot_paid || 0);
    const outstandingAmount = Math.max(0, balanceAmount);
    const creditAmount = Math.max(0, -balanceAmount);
    const { data, setData, post, put, processing, errors, isDirty } = useForm({
        booking_id: booking.id,
        redeemer_name: booking.lead_name,
        type_pay_option_id: '',
        type_payment_id: '',
        gateway_id: 2,
        status_payment_id: 2,
        payment_options: {}, // store checkboxes here
        payment_methods: {}, // for type_payments
        ex_vat_amount: outstandingAmount.toFixed(2),
        lookup_item_id: vatLookup.id,
        ...calculateVatFields(outstandingAmount),
        additional_amount: Number(pending_extras_total || 0).toFixed(2),
        payment_date: booking.due_date,
        updated_by_id: auth.user.id,
        short_payment_note: '',
        additional_payment_note: pending_extras_note || '',
        note: '',
        reference: booking.reference,
        meta: '',
        team_id: booking.team_id,
    });

    const [showPayLinkModal, setShowPayLinkModal] = useState(false);
    const [showEditBookingModal, setShowEditBookingModal] = useState(false);
    const [payLinkSending, setPayLinkSending] = useState(false);
    const [creditTarget, setCreditTarget] = useState(null);
    const [applyingCredit, setApplyingCredit] = useState(false);
    const [showRefundModal, setShowRefundModal] = useState(false);
    const [refundProcessing, setRefundProcessing] = useState(false);
    const [refundData, setRefundData] = useState({
        refund_type: 'booking',
        refund_amount: '',
        refund_note: '',
    });

    const payOnlineOption = type_pay_options.find((option) => {
        const slug = (option.slug || '').toLowerCase();
        return slug === 'pay_online' || /pay\s*online/i.test(option.name || '');
    });
    const payOfflineOption = type_pay_options.find((option) => {
        const slug = (option.slug || '').toLowerCase();
        return slug === 'pay_offline' || /pay\s*offline/i.test(option.name || '');
    });
    const creditCardOption = type_payments.find((option) => {
        const slug = (option.slug || '').toLowerCase();
        return slug === 'credit_card' || /credit\s*card/i.test(option.name || '');
    });
    const cashOption = type_payments.find((option) => {
        const slug = (option.slug || '').toLowerCase();
        return slug === 'cash' || /cash/i.test(option.name || '');
    });
    const isPayOnline = !!payOnlineOption && data.type_pay_option_id === payOnlineOption.id;

    const amountDue = outstandingAmount;
    const pendingExtras = Number(pending_extras_total || 0);
    const bookingRefundableAmount = Number(booking_refundable_amount || 0);
    const additionalRefundableAmount = Number(additional_refundable_amount || 0);
    const isFullyPaid = amountDue <= 0;
    const paymentAmount = Number(data.ex_vat_amount || 0);
    const additionalAmount = Number(data.additional_amount || 0);
    const totalReceived = paymentAmount + additionalAmount;
    const isAdjustedPayment = Math.abs(paymentAmount - amountDue) > 0.01;
    const hasAdditionalPayment = additionalAmount > 0.01;
    const requiresShortPaymentNote = isAdjustedPayment;
    const requiresAdditionalPaymentNote = hasAdditionalPayment;
    const leadEmail = booking?.customer?.email_address || booking?.lead_email || '';
    const paymentStatusClass = (status) => {
        if (status === 'refund') return 'bg-red-100 text-red-700';
        if (status === 'allocated') return 'bg-blue-100 text-blue-700';
        return 'bg-green-100 text-green-700';
    };
    const goToBookingEdit = (bookingItemId = null) => {
        const params = bookingItemId
            ? { booking: booking.id, booking_item_id: bookingItemId, return_to_payment: 1 }
            : { booking: booking.id, return_to_payment: 1 };

        router.get(route('admin.bookings.edit', params));
    };

    const handleEditBookingPrice = () => {
        if (isCancelledBooking) {
            showToast('This booking is cancelled. Reinstate it before changing prices or promos.', 'error');
            return;
        }
        if (bookingItems.length <= 1) {
            goToBookingEdit(bookingItems[0]?.id);
            return;
        }

        setShowEditBookingModal(true);
    };

    useEffect(() => {
        if (flash?.success) {
            showToast(flash.success, "success");
        }
        if (flash?.error) {
            showToast(flash.error, "error");
        }
    }, [flash, showToast]);
    useEffect(() => {
        if (!payOfflineOption || data.type_pay_option_id) return;
        setData((prev) => ({
            ...prev,
            payment_options: {
                ...prev.payment_options,
                [payOfflineOption.id]: true,
            },
            type_pay_option_id: payOfflineOption.id,
            ...(cashOption
                ? {
                    payment_methods: {
                        ...prev.payment_methods,
                        [cashOption.id]: true,
                    },
                    type_payment_id: cashOption.id,
                }
                : {}),
        }));
    }, [payOfflineOption, cashOption, data.type_pay_option_id, setData]);
    const handleChange = (target, value) => {
        if (target === 'ex_vat_amount') {
            setData((prev) => ({
                ...prev,
                ex_vat_amount: value,
                ...calculateVatFields(value),
            }));
            return;
        }
        setData(target, value);
        console.log('target----- ', target);
        console.log('value----- ', value);
        console.log('data', data);
    };

    // handle checkbox change (exclusive per group)
    // const handleExclusiveChange = (groupKeys, selectedKey) => {
    //     // reset all group keys to false
    //     const reset = groupKeys.reduce((acc, key) => {
    //         acc[key] = false;
    //         return acc;
    //     }, {});

    //     // set only the selected one to true
    //     setData({
    //         ...data,
    //         ...reset,
    //         [selectedKey]: true,
    //     });
    // };
    const handleCheckboxChange = (group, id) => {
        // reset whole group to false
        const reset = Object.keys(data[group]).reduce((acc, key) => {
            acc[key] = false;
            return acc;
        }, {});

        // set only the selected one to true
        setData(group, {
            ...reset,
            [id]: true,
        });
        if (group == "payment_options") {
            setData('type_pay_option_id', id);
            const paymentReset = Object.keys(data.payment_methods).reduce((acc, key) => {
                acc[key] = false;
                return acc;
            }, {});
            if (payOnlineOption && creditCardOption && id === payOnlineOption.id) {
                setData('payment_methods', {
                    ...paymentReset,
                    [creditCardOption.id]: true,
                });
                setData('type_payment_id', creditCardOption.id);
            }
            if (payOfflineOption && cashOption && id === payOfflineOption.id) {
                setData('payment_methods', {
                    ...paymentReset,
                    [cashOption.id]: true,
                });
                setData('type_payment_id', cashOption.id);
            }
        }
        if (group == "payment_methods") {
            setData('type_payment_id', id);
        }
    };
    const handleSubmit = (e) => {
        e.preventDefault();
        console.log('booking', booking);
        console.log('data', data);
        if (requiresShortPaymentNote && !String(data.short_payment_note || '').trim()) {
            showToast('Please add a short/adjusted payment note.', 'error');
            return;
        }
        if (requiresAdditionalPaymentNote && !String(data.additional_payment_note || '').trim()) {
            showToast('Please add an additional amount note.', 'error');
            return;
        }
        if (isCancelledBooking) {
            showToast('This booking is cancelled. Reinstate it before recording a new payment.', 'error');
            return;
        }
        if (mode === "create") {
            post(route("admin.booking-payments.store"), {
                onSuccess: () => console.log('success'),
            });
        } else if (mode === "edit") {
            put(route("admin.booking-payments.update", booking.id), {
                onSuccess: () => console.log('success'),
            });
        }
    };
    const handleSendPayLink = async () => {
        if (isCancelledBooking) {
            showToast('This booking is cancelled. Reinstate it before sending a PayLink.', 'error');
            return;
        }
        setPayLinkSending(true);
        try {
            await axios.post(route('admin.booking-payments.paylink', booking.id));
            showToast('PayLink sent to the client.', 'success');
            setShowPayLinkModal(false);
        } catch (error) {
            console.error('PayLink send failed:', error);
            showToast('Failed to send PayLink. Please try again.', 'error');
        } finally {
            setPayLinkSending(false);
        }
    };
    const openRefundModal = () => {
        if (isCancelledBooking) {
            showToast('This booking is cancelled. Reinstate it before recording a refund.', 'error');
            return;
        }
        setRefundData({
            refund_type: bookingRefundableAmount > 0 ? 'booking' : 'additional',
            refund_amount: '',
            refund_note: '',
        });
        setShowRefundModal(true);
    };

    const handleRefundSubmit = async (e) => {
        e.preventDefault();
        if (isCancelledBooking) {
            showToast('This booking is cancelled. Reinstate it before recording a refund.', 'error');
            return;
        }
        const selectedAvailable = refundData.refund_type === 'booking' ? bookingRefundableAmount : additionalRefundableAmount;
        const refundAmount = Number(refundData.refund_amount || 0);

        if (refundAmount <= 0) {
            showToast('Please enter a refund amount.', 'error');
            return;
        }
        if (refundAmount > selectedAvailable) {
            showToast(`Refund amount cannot exceed R${selectedAvailable.toFixed(2)}.`, 'error');
            return;
        }
        if (!String(refundData.refund_note || '').trim()) {
            showToast('Please add a refund note.', 'error');
            return;
        }

        setRefundProcessing(true);
        router.post(route('admin.booking-payments.refund', booking.id), refundData, {
            preserveScroll: true,
            onSuccess: () => {
                setShowRefundModal(false);
            },
            onError: (formErrors) => {
                const firstError = Object.values(formErrors || {})?.[0];
                showToast(Array.isArray(firstError) ? firstError[0] : (firstError || 'Refund could not be recorded.'), 'error');
            },
            onFinish: () => setRefundProcessing(false),
        });
    };

    const applyCredit = () => {
        if (!creditTarget || applyingCredit) return;
        setApplyingCredit(true);
        router.post(route('admin.booking-payments.apply-credit', booking.id), creditTarget.option, {
            preserveScroll: true,
            // Reset the payment form, including the old prefilled extras amount.
            preserveState: false,
            onError: (errors) => showToast(Object.values(errors)[0] || 'Could not apply credit.', 'error'),
            onFinish: () => setApplyingCredit(false),
        });
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-gray-800 leading-tight">Submit Payment</h2>}
        >
            <Head title="Dashboard" />
            {creditTarget && (
                <ConfirmModal
                    title="Apply credit to extra?"
                    message={`Apply ${formatMoney(creditTarget.option.amount_cents / 100)} of the existing credit on ${booking.reference} to ${creditTarget.name}? No new payment or refund will be made.`}
                    confirmText="Apply credit"
                    cancelText="Cancel"
                    onConfirm={applyCredit}
                    onClose={() => setCreditTarget(null)}
                />
            )}

            <div className="bg-white p-6 ">
                {isCancelledBooking && (
                    <CancelledBookingBanner message={isPaymentExpiredBooking
                        ? "This unpaid booking's payment window expired. Payment history is available for review only until staff restore it safely."
                        : "Payment history is available for review only. Reinstate the booking before recording payments, refunds, PayLinks, or price changes."} />
                )}
                {/* top */}
                <div className="flex justify-between items-center mb-6">
                    <span>
                        {isDirty && (<p className="text-yellow-600 text-sm mt-1">You have unsaved changes</p>)}
                    </span>
                </div>
                {/* bottom */}

                <div className="flex flex-col items-center ">
                    <span className='flex items-center justify-between w-full py-4 border-b border-gray-300'>
                        <span className="text-booking-card-heading block text-start">Submit Payment </span>
                    </span>
                    <div className="flex flex-col w-full pr-[51px]  gap-2 ">
                        <div className="flex flex-wrap gap-4 items-center justify-start ">
                            {/* {type_pay_options.map(({ id, name, slug }) => (
                                <CustomCheckbox
                                    key={id}
                                    label={name}
                                    name={slug}
                                    checked={data[slug] || false}
                                    onChange={() =>
                                        handleExclusiveChange(
                                            type_pay_options.map(o => o.slug), // group keys
                                            slug
                                        )
                                    }
                                    errors={errors}
                                />
                            ))}  */}
                            {visiblePayOptions.map(({ id, name }) => (
                                <CustomCheckbox
                                    key={id}
                                    label={name}
                                    name={id}
                                    checked={data.payment_options[id] || false}
                                    onChange={(checked) => handleCheckboxChange("payment_options", id, checked)}
                                    errors={errors}
                                />
                            ))}

                        </div>
                        {!isPayOnline && (
                            <div className="flex flex-wrap gap-4 items-center justify-start ">
                                {/* {type_payments.map(({ id, name, slug }) => (
                                    <CustomCheckbox
                                        key={id}
                                        label={name}
                                        name={slug}
                                        checked={data[slug] || false}
                                        onChange={() =>
                                            handleExclusiveChange(
                                                type_payments.map(p => p.slug), // group keys
                                                slug
                                            )
                                        }
                                        errors={errors}
                                    />
                                ))} */}
                                {visiblePaymentMethods.map(({ id, name }) => (
                                    <CustomCheckbox
                                        key={id}
                                        label={name}
                                        name={id}
                                        checked={data.payment_methods[id] || false}
                                        onChange={(checked) => handleCheckboxChange("payment_methods", id, checked)}
                                        errors={errors}
                                    />
                                ))}
                            </div>
                        )}
                    </div>
                    {isPayOnline ? (
                        <div className="flex flex-col w-full pr-[51px] gap-4">
                            <div className="flex items-center gap-4">
                                <OutlineButton
                                    title="Send PayLink"
                                    onClick={() => setShowPayLinkModal(true)}
                                    props={{ type: 'button', disabled: isCancelledBooking || isFullyPaid }}
                                />
                                {isFullyPaid && (
                                    <span className="text-sm text-red-500">Booking already paid.</span>
                                )}
                            </div>
                            <p className="text-sm text-gray-600">
                                Send a secure PayLink to the client. They will complete payment via PayFast.
                            </p>
                        </div>
                    ) : (
                        <div className="flex flex-col w-full pr-[51px] gap-4">
                            <div className="rounded-[10px] border border-secondary-100 bg-white shadow px-6 py-5">
                                <div className="grid grid-cols-1 xl:grid-cols-2 gap-x-8 gap-y-4">
                                    <div className="flex items-center justify-between gap-5">
                                        <span className="text-booking-lbl-main w-[180px] font-normal text-right">Booking Total</span>
                                        <div className="flex items-center justify-between flex-1 min-w-[180px] h-[43px] bg-[#DBECFD4D] pl-[17px] pr-[17px] py-[12.5px] rounded-[6px]">
                                            <span className="text-booking-lbl-main-sub text-[#4D81E7]">R {Number(booking.grand_tot_due || 0).toFixed(2)}</span>
                                        </div>
                                    </div>
                                    <div className="flex items-center justify-between gap-5">
                                        <span className="text-booking-lbl-main w-[180px] font-normal text-right">Paid Against Booking</span>
                                        <div className="flex items-center justify-between flex-1 min-w-[180px] h-[43px] bg-[#DBECFD4D] pl-[17px] pr-[17px] py-[12.5px] rounded-[6px]">
                                            <span className="text-booking-lbl-main-sub text-[#4D81E7]">R {bookingRefundableAmount.toFixed(2)}</span>
                                        </div>
                                    </div>
                                    <div className="flex items-center justify-between gap-5">
                                        <span className="text-booking-lbl-main w-[180px] font-normal text-right">{creditAmount > 0 ? 'Credit On Booking' : 'Outstanding To Pay'}</span>
                                        <div className="flex items-center justify-between flex-1 min-w-[180px] h-[43px] bg-[#DBECFD4D] pl-[17px] pr-[17px] py-[12.5px] rounded-[6px]">
                                            <span className={`text-booking-lbl-main-sub ${creditAmount > 0 ? 'text-[#4D81E7]' : 'text-[#FF0000]'}`}>R {(creditAmount > 0 ? creditAmount : amountDue).toFixed(2)}</span>
                                        </div>
                                    </div>
                                    <div className="flex items-center justify-between gap-5">
                                        <span className="text-booking-lbl-main w-[180px] font-normal text-right">Extras Refundable</span>
                                        <div className="flex items-center justify-between flex-1 min-w-[180px] h-[43px] bg-[#DBECFD4D] pl-[17px] pr-[17px] py-[12.5px] rounded-[6px]">
                                            <span className="text-booking-lbl-main-sub text-[#AFAFAF]">R {additionalRefundableAmount.toFixed(2)}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div>
                                <h3 className="text-base font-semibold text-gray-900">Record a New Payment</h3>
                                <p className="text-xs text-gray-500">Use this section to capture money received now. Use Refund Payment only for money already received and being returned.</p>
                            </div>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 ">
                                {pendingExtras > 0 && (
                                    <div className="sm:col-span-2 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                                        <div className="font-semibold">Pending booking extra: R{pendingExtras.toFixed(2)}</div>
                                        <div>{pending_extras_note || 'Extra amount has been prefilled below.'}</div>
                                        {!isCancelledBooking && Object.keys(credit_options).length > 0 && (
                                            <p className="mt-1">Use the existing credit below instead of collecting another payment.</p>
                                        )}
                                        {bookingExtrasList.length > 0 && (
                                            <div className="mt-2 space-y-1">
                                                {bookingExtrasList.map((extra) => {
                                                    const total = Number(extra.total_amount || 0);
                                                    const allocated = Number(extra.allocated_amount || 0);
                                                    const pending = Math.max(0, total - allocated);
                                                    const option = credit_options[extra.id];
                                                    return (
                                                        <div key={extra.id} className="flex flex-wrap items-center justify-between gap-2 text-xs">
                                                            <span>{extra.name || extra.description || 'Extra'} ({Number(extra.quantity || 0)} x R{Number(extra.unit_price || 0).toFixed(2)})</span>
                                                            <span>Pending R{pending.toFixed(2)} / R{total.toFixed(2)}</span>
                                                            {option && !isCancelledBooking && (
                                                                <OutlineButton
                                                                    title={`Apply ${formatMoney(option.amount_cents / 100)} credit to extra`}
                                                                    props={{ type: 'button', disabled: applyingCredit }}
                                                                    onClick={() => setCreditTarget({ option, name: extra.name || extra.description || 'this extra' })}
                                                                />
                                                            )}
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        )}
                                    </div>
                                )}
                                <div>
                                    <CustomInputText
                                        title="Booking Payment Amount"
                                        name="ex_vat_amount"
                                        type='text'
                                        value={data.ex_vat_amount}
                                        onChange={(e) => { handleChange(e.target.name, e.target.value) }}
                                        errors={errors}
                                    />
                                    <p className="text-xs text-gray-500 -mt-2">
                                        New amount being paid toward the outstanding booking balance. Outstanding to pay: R{amountDue.toFixed(2)}{creditAmount > 0 ? `; credit on booking: R${creditAmount.toFixed(2)}.` : '.'}
                                    </p>
                                </div>
                                <div>
                                    <CustomInputText
                                        title={requiresShortPaymentNote ? "Short / Adjusted Payment Note (required)" : "Short / Adjusted Payment Note"}
                                        name="short_payment_note"
                                        type='text'
                                        value={data.short_payment_note}
                                        onChange={(e) => { handleChange(e.target.name, e.target.value) }}
                                        errors={errors}
                                    />
                                    <p className="text-xs text-gray-500 -mt-2">
                                        Required when the booking payment amount is less than or different from the outstanding balance.
                                    </p>
                                </div>

                            </div>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 ">
                                <CustomInputText
                                    title="Redeemer Name"
                                    name="redeemer_name"
                                    type='text'
                                    value={data.redeemer_name}
                                    onChange={(e) => { handleChange(e.target.name, e.target.value); }}
                                    errors={errors}
                                />

                                <CustomInputText
                                    title="Payment Date"
                                    name="payment_date"
                                    type='date'
                                    value={data.payment_date}

                                    onChange={(e) => { handleChange(e.target.name, e.target.value); }}
                                    errors={errors}
                                />
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 ">
                                <div>
                                    <CustomInputText
                                        title="Additional Amount"
                                        name="additional_amount"
                                        type='text'
                                        value={data.additional_amount}
                                        onChange={(e) => { handleChange(e.target.name, e.target.value) }}
                                        errors={errors}
                                    />
                                    <p className="text-xs text-gray-500 -mt-2">
                                        Optional non-booking amount such as tip, food, drinks, or merchandise. Not added to booking VAT/invoice balance.
                                    </p>
                                </div>
                                <div>
                                    <CustomInputText
                                        title={requiresAdditionalPaymentNote ? "Additional Amount Note (required)" : "Additional Amount Note"}
                                        name="additional_payment_note"
                                        type='text'
                                        value={data.additional_payment_note}
                                        onChange={(e) => { handleChange(e.target.name, e.target.value) }}
                                        errors={errors}
                                    />
                                    <p className="text-xs text-gray-500 -mt-2">
                                        Required when recording tips, food, drinks, merchandise, or other non-booking amounts.
                                    </p>
                                </div>
                            </div>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 ">
                                <div className="flex flex-col justify-center rounded-md border border-gray-200 bg-gray-50 px-4 py-3">
                                    <span className="text-xs uppercase tracking-wide text-gray-500">Total Received</span>
                                    <span className="text-lg font-semibold text-gray-900">R{totalReceived.toFixed(2)}</span>
                                </div>

                            </div>
                            <div className="flex flex-row flex-wrap items-center w-full gap-4 ">
                                <OutlineButton
                                    title="Edit Booking Price / Promo"
                                    onClick={handleEditBookingPrice}
                                    width="w-[220px]"
                                    props={{ type: 'button', disabled: isCancelledBooking }}
                                />
                                <BlueButton
                                    title="Add Payment Now"
                                    width="w-[169px]"
                                    onClick={handleSubmit}
                                    disabled={processing || isCancelledBooking || (isFullyPaid && !hasAdditionalPayment)}
                                    type="submit"
                                />
                                <OutlineButton
                                    title="Refund Payment"
                                    onClick={openRefundModal}
                                    width="w-[169px]"
                                    props={{ type: 'button', disabled: isCancelledBooking || (bookingRefundableAmount <= 0 && additionalRefundableAmount <= 0) }}
                                />
                                {isFullyPaid && !hasAdditionalPayment && (
                                    <span className="text-sm text-red-500">Booking already paid. Add an additional amount to record extras.</span>
                                )}
                                {isCancelledBooking && (
                                    <span className="text-sm text-amber-600">This booking is cancelled. Payment history is available for review only.</span>
                                )}
                            </div>

                            <div className="booking-data-table-card">
                                <div className="booking-data-table-header">
                                    <div>
                                        <h3 className="text-base font-semibold text-gray-900">Payment History</h3>
                                        <p className="text-xs text-gray-500">Booking payment rows and additional non-booking amounts captured for this booking.</p>
                                    </div>
                                </div>
                                <div className="overflow-x-auto">
                                    <table className="booking-data-table">
                                        <thead className="booking-data-table-head">
                                            <tr>
                                                <th className="booking-data-table-th">TX Created At</th>
                                                <th className="booking-data-table-th">Date Received</th>
                                                <th className="booking-data-table-th">Settled / Due On</th>
                                                <th className="booking-data-table-th">Status</th>
                                                <th className="booking-data-table-th">Message</th>
                                                <th className="booking-data-table-th">TX Reference</th>
                                                <th className="booking-data-table-th text-right">Amount</th>
                                                <th className="booking-data-table-th">Method</th>
                                                <th className="booking-data-table-th">Capturer</th>
                                            </tr>
                                        </thead>
                                        <tbody className="booking-data-table-body">
                                            {paymentHistory.length > 0 ? (
                                                paymentHistory.map((payment) => (
                                                    <tr key={payment.id} className="hover:bg-gray-50">
                                                        <td className="booking-data-table-td">{payment.created_at || '-'}</td>
                                                        <td className="booking-data-table-td">{payment.payment_date || '-'}</td>
                                                        <td className="booking-data-table-td">{payment.settled_due_on || '-'}</td>
                                                        <td className="booking-data-table-td">
                                                            <span className={`inline-flex items-center rounded-full px-2 py-1 text-xs font-medium ${paymentStatusClass(payment.status)}`}>
                                                                {payment.status || 'Success'}
                                                            </span>
                                                        </td>
                                                        <td className="booking-data-table-message">{payment.message || '-'}</td>
                                                        <td className="booking-data-table-td">{payment.reference || '-'}</td>
                                                        <td className={`booking-data-table-td text-right font-medium ${Number(payment.amount || 0) < 0 ? 'text-red-700' : 'text-gray-900'}`}>{formatMoney(payment.amount)}</td>
                                                        <td className="booking-data-table-td">{payment.method || '-'}</td>
                                                        <td className="booking-data-table-td">{payment.capturer || '-'}</td>
                                                    </tr>
                                                ))
                                            ) : (
                                                <tr>
                                                    <td className="p-4 text-sm text-gray-500" colSpan="9">
                                                        No payments have been recorded for this booking yet.
                                                    </td>
                                                </tr>
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    )}
                </div>
            </div>

            <Modal show={showRefundModal} onClose={() => setShowRefundModal(false)} maxWidth="lg">
                <form onSubmit={handleRefundSubmit} className="p-6 space-y-5">
                    <div>
                        <h3 className="text-lg font-semibold">Refund a Payment</h3>
                        <p className="text-sm text-gray-600">Refund money that has already been received. Choose whether the refund comes from the booking balance or from additional/extras.</p>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <label className={`rounded-xl border p-4 cursor-pointer ${refundData.refund_type === 'booking' ? 'border-blue-500 bg-blue-50' : 'border-gray-200 bg-white'} ${bookingRefundableAmount <= 0 ? 'opacity-50 cursor-not-allowed' : ''}`}>
                            <div className="flex items-start gap-3">
                                <input
                                    type="radio"
                                    name="refund_type"
                                    value="booking"
                                    checked={refundData.refund_type === 'booking'}
                                    disabled={bookingRefundableAmount <= 0}
                                    onChange={(e) => setRefundData((prev) => ({ ...prev, refund_type: e.target.value, refund_amount: '' }))}
                                    className="mt-1"
                                />
                                <span>
                                    <span className="block font-semibold text-gray-900">Booking payment refund</span>
                                    <span className="block text-xs text-gray-500">Paid against booking: R{bookingRefundableAmount.toFixed(2)}. Refunds here reduce paid amount and can reopen the booking balance.</span>
                                </span>
                            </div>
                        </label>
                        <label className={`rounded-xl border p-4 cursor-pointer ${refundData.refund_type === 'additional' ? 'border-blue-500 bg-blue-50' : 'border-gray-200 bg-white'} ${additionalRefundableAmount <= 0 ? 'opacity-50 cursor-not-allowed' : ''}`}>
                            <div className="flex items-start gap-3">
                                <input
                                    type="radio"
                                    name="refund_type"
                                    value="additional"
                                    checked={refundData.refund_type === 'additional'}
                                    disabled={additionalRefundableAmount <= 0}
                                    onChange={(e) => setRefundData((prev) => ({ ...prev, refund_type: e.target.value, refund_amount: '' }))}
                                    className="mt-1"
                                />
                                <span>
                                    <span className="block font-semibold text-gray-900">Additional amount refund</span>
                                    <span className="block text-xs text-gray-500">Additional/extras received: R{additionalRefundableAmount.toFixed(2)}. Use for tips, food, drinks, or merchandise; booking VAT/invoice balance is not changed.</span>
                                </span>
                            </div>
                        </label>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <CustomInputText
                            title="Refund Amount"
                            name="refund_amount"
                            type="text"
                            value={refundData.refund_amount}
                            onChange={(e) => setRefundData((prev) => ({ ...prev, refund_amount: e.target.value }))}
                            errors={{}}
                        />
                        <div className="flex flex-col justify-center rounded-md border border-gray-200 bg-gray-50 px-4 py-3">
                            <span className="text-xs uppercase tracking-wide text-gray-500">Maximum Refund For Selected Type</span>
                            <span className="text-lg font-semibold text-gray-900">R{(refundData.refund_type === 'booking' ? bookingRefundableAmount : additionalRefundableAmount).toFixed(2)}</span>
                        </div>
                    </div>

                    <p className="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800">This creates a negative payment row and audit log. It does not delete or edit the original payment.</p>

                    <CustomTextarea
                        label="Refund Note (required)"
                        name="refund_note"
                        value={refundData.refund_note}
                        onChange={(e) => setRefundData((prev) => ({ ...prev, refund_note: e.target.value }))}
                        rows={4}
                        placeholder="Explain why this refund is being recorded."
                    />

                    <div className="flex justify-end gap-3 pt-2">
                        <OutlineButton
                            title="Cancel"
                            onClick={() => setShowRefundModal(false)}
                            props={{ type: 'button', disabled: refundProcessing }}
                        />
                        <BlueButton
                            title={refundProcessing ? 'Refunding...' : 'Record Refund'}
                            onClick={handleRefundSubmit}
                            disabled={refundProcessing}
                            props={{ type: 'button' }}
                            width="w-[150px]"
                        />
                    </div>
                </form>
            </Modal>

            <Modal show={showPayLinkModal} onClose={() => setShowPayLinkModal(false)} maxWidth="md">
                <div className="p-6 space-y-4">
                    <div>
                        <h3 className="text-lg font-semibold">Send PayFast PayLink</h3>
                        <p className="text-sm text-gray-600">Confirm the payment details below.</p>
                    </div>

                    <div className="space-y-2 text-sm">
                        <div className="flex justify-between gap-4">
                            <span className="text-gray-600">Booking Reference</span>
                            <span className="font-medium text-right">{booking.reference}</span>
                        </div>
                        <div className="flex justify-between gap-4">
                            <span className="text-gray-600">Lead Name</span>
                            <span className="font-medium text-right">{booking.lead_name}</span>
                        </div>
                        <div className="flex justify-between gap-4">
                            <span className="text-gray-600">Lead Email</span>
                            <span className="font-medium text-right">{leadEmail || '—'}</span>
                        </div>
                        <div className="flex justify-between gap-4">
                            <span className="text-gray-600">Outstanding Total</span>
                            <span className="font-semibold text-right">R{amountDue.toFixed(2)}</span>
                        </div>
                    </div>

                    {!leadEmail && (
                        <div className="text-sm text-red-600">
                            This booking does not have a customer email address. Please update the lead customer email first.
                        </div>
                    )}

                    <div className="flex justify-end gap-3 pt-2">
                        <OutlineButton
                            title="Cancel"
                            onClick={() => setShowPayLinkModal(false)}
                            props={{ type: 'button', disabled: payLinkSending }}
                        />
                        <BlueButton
                            title={payLinkSending ? 'Sending...' : 'Send'}
                            onClick={handleSendPayLink}
                            disabled={payLinkSending || isCancelledBooking || isFullyPaid || !leadEmail}
                            props={{ type: 'button' }}
                            width="w-[140px]"
                        />
                    </div>
                </div>
            </Modal>

            <Modal show={showEditBookingModal} onClose={() => setShowEditBookingModal(false)} maxWidth="2xl">
                <div className="p-6 space-y-5">
                    <div>
                        <h3 className="text-lg font-semibold text-gray-900">Choose Activity To Edit</h3>
                        <p className="text-sm text-gray-600">
                            Price changes, birthday specials, discounts, and promo codes are managed on the booking edit screen before payment is recorded.
                        </p>
                    </div>

                    <div className="space-y-3">
                        {bookingItems.map((item) => (
                            <div key={item.id} className="rounded-[10px] border border-gray-200 bg-white p-4 shadow-sm">
                                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div>
                                        <p className="text-sm font-semibold text-gray-900">
                                            {item.service?.name || 'Activity'} {item.season?.name ? `- ${item.season.name}` : ''}
                                        </p>
                                        <p className="text-xs text-gray-500">
                                            {formatDate(item.booking_inventory?.date)} at {formatTime(item)}
                                        </p>
                                        <p className="text-xs text-gray-500">
                                            Adults {Number(item.pax_adults || 0)} | Children {Number(item.pax_children || 0)} | Guides {Number(item.pax_guides || 0)}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        <span className="text-sm font-semibold text-gray-900">{formatMoney(activityTotal(item))}</span>
                                        <BlueButton
                                            title="Edit"
                                            width="w-[100px]"
                                            onClick={() => goToBookingEdit(item.id)}
                                            type="button"
                                        />
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>

                    <div className="flex justify-end">
                        <OutlineButton
                            title="Cancel"
                            onClick={() => setShowEditBookingModal(false)}
                            width="w-[120px]"
                            props={{ type: 'button' }}
                        />
                    </div>
                </div>
            </Modal>
        </AuthenticatedLayout>
    );
}
