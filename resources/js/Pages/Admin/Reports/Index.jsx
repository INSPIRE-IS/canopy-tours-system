import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import axios from 'axios';
import CustomSelect from '@/Components/CustomSelect';
import BlueButton from '@/Components/BlueButton';
import CustomCheckbox from '@/Components/CustomCheckbox';
import { useToast } from '@/Context/ToastContext';

const formatDate = (date) => date.toISOString().slice(0, 10);
const deliveryOptions = [
    { id: 'download', name: 'Download now' },
    { id: 'email', name: 'Email when ready' },
    { id: 'preview', name: 'View online (maximum 2 months)' },
];

const reportButtonTitle = (delivery, label) => (
    delivery === 'preview' ? `View ${label}` : `Export ${label}`
);

const previewDateError = ({ start_date: startDate, end_date: endDate }) => {
    if (!startDate || !endDate) {
        return 'Choose a start and end date before viewing a report online.';
    }

    const start = new Date(`${startDate}T00:00:00`);
    const end = new Date(`${endDate}T00:00:00`);
    if (end < start) {
        return 'The report end date must be on or after the start date.';
    }

    const targetMonthStart = new Date(start.getFullYear(), start.getMonth() + 2, 1);
    const targetMonthEnd = new Date(start.getFullYear(), start.getMonth() + 3, 0);
    const maximumEnd = new Date(
        targetMonthStart.getFullYear(),
        targetMonthStart.getMonth(),
        Math.min(start.getDate(), targetMonthEnd.getDate())
    );

    return end > maximumEnd
        ? 'Online report viewing is limited to a maximum period of two months.'
        : null;
};

function ServiceCheckboxGroup({ services = [], selectedIds = [], onChange }) {
    const selectedSet = new Set(selectedIds.map(String));

    const toggleService = (serviceId) => {
        const id = String(serviceId);
        const next = selectedSet.has(id)
            ? selectedIds.filter(selectedId => String(selectedId) !== id)
            : [...selectedIds, id];
        onChange(next);
    };

    return (
        <div>
            <div className="flex items-center justify-between gap-3 mb-2">
                <div>
                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                        Services
                    </label>
                    <p className="text-xs text-gray-500 mt-1">Leave all unticked to include all services.</p>
                </div>
                <div className="flex gap-2 text-xs">
                    <button
                        type="button"
                        className="text-primary-7 hover:underline"
                        onClick={() => onChange(services.map(service => String(service.id)))}
                    >
                        Select all
                    </button>
                    <button
                        type="button"
                        className="text-gray-500 hover:underline"
                        onClick={() => onChange([])}
                    >
                        Clear
                    </button>
                </div>
            </div>
            <div className="grid gap-2 md:grid-cols-3 border border-gray-200 rounded-[10px] p-3">
                {services.map((service) => (
                    <label key={service.id} className="flex items-center gap-2 text-sm text-gray-700">
                        <input
                            type="checkbox"
                            className="rounded border-gray-300 text-primary-7 focus:ring-primary-7"
                            checked={selectedSet.has(String(service.id))}
                            onChange={() => toggleService(service.id)}
                        />
                        <span>{service.name}</span>
                    </label>
                ))}
            </div>
        </div>
    );
}

export default function Index({ auth, services = [], paymentTypes = [], wholesalers = [], promotions = [], canViewGiftVoucherSales = false }) {
    const { showToast } = useToast();
    const today = new Date();
    const defaultEnd = formatDate(today);
    const defaultStart = formatDate(new Date(today.getFullYear(), today.getMonth(), today.getDate() - 30));
    const defaultMarketingStart = formatDate(new Date(today.getFullYear(), today.getMonth() - 2, today.getDate()));
    const voucherToday = formatDate(new Date(today.getTime() - today.getTimezoneOffset() * 60_000));

    const [bookingFilters, setBookingFilters] = useState({
        start_date: defaultStart,
        end_date: defaultEnd,
        service_id: '',
        delivery: 'download',
    });

    const [paymentFilters, setPaymentFilters] = useState({
        start_date: defaultStart,
        end_date: defaultEnd,
        service_id: '',
        type_payment_id: '',
        delivery: 'download',
    });

    const [giftVoucherFilters, setGiftVoucherFilters] = useState({
        start_date: `${voucherToday.slice(0, 7)}-01`,
        end_date: voucherToday,
        delivery: 'preview',
    });

    const [manifestFilters, setManifestFilters] = useState({
        start_date: defaultStart,
        end_date: defaultEnd,
        service_id: '',
        include_group_type: false,
        include_nationality: false,
        include_guardian: false,
        include_referral: false,
        include_gender: false,
        include_medical: false,
        include_medical_detail: false,
        include_fitness: false,
        include_pregnancy: false,
        include_duplicate_checkins: false,
        delivery: 'download',
    });

    const [marketingFilters, setMarketingFilters] = useState({
        start_date: defaultMarketingStart,
        end_date: defaultEnd,
        service_id: '',
        delivery: 'download',
    });

    const [franchiseFilters, setFranchiseFilters] = useState({
        start_date: defaultStart,
        end_date: defaultEnd,
        service_ids: [],
        delivery: 'download',
    });

    const [wholesalerFilters, setWholesalerFilters] = useState({
        start_date: defaultStart,
        end_date: defaultEnd,
        service_id: '',
        wholesaler_id: '',
        delivery: 'download',
    });

    const [promoFilters, setPromoFilters] = useState({
        start_date: defaultStart,
        end_date: defaultEnd,
        service_id: '',
        promotion_id: '',
        delivery: 'download',
    });

    const [adjustmentFilters, setAdjustmentFilters] = useState({
        start_date: defaultStart,
        end_date: defaultEnd,
        service_id: '',
        delivery: 'download',
    });

    const buildParams = (report, filters) => {
        const params = { report, ...filters };
        Object.keys(params).forEach((key) => {
            if (
                params[key] === ''
                || params[key] === null
                || params[key] === undefined
                || params[key] === false
                || (Array.isArray(params[key]) && params[key].length === 0)
            ) {
                delete params[key];
            }
        });
        return params;
    };

    const exportReport = async (report, filters) => {
        if (report === 'online_gift_voucher_sales') {
            if (!filters.start_date || !filters.end_date) {
                showToast('Choose both payment dates.', 'error');
                return;
            }
            if (filters.end_date < filters.start_date) {
                showToast('The report end date must be on or after the start date.', 'error');
                return;
            }
        }

        const params = buildParams(report, filters);
        if (filters.delivery === 'preview') {
            const dateError = previewDateError(filters);
            if (dateError) {
                showToast(dateError, 'error');
                return;
            }

            delete params.delivery;
            window.open(
                route('admin.reports.preview', params),
                '_blank',
                'noopener,noreferrer'
            );
            return;
        }

        if (filters.delivery === 'email') {
            try {
                const response = await axios.post(route('admin.reports.export'), params);
                showToast(response?.data?.message || 'Report queued. You will receive an email shortly.', 'success');
            } catch (error) {
                showToast('Failed to queue report. Please try again.', 'error');
            }
            return;
        }

        try {
            const response = await axios.get(route('admin.reports.export'), {
                params,
                responseType: 'blob',
            });
            const contentDisposition = response.headers?.['content-disposition'] || '';
            const filenameMatch = contentDisposition.match(/filename="?([^"]+)"?/);
            const fallbackName = `${report}-report.xlsx`;
            const filename = filenameMatch?.[1] || fallbackName;
            const url = window.URL.createObjectURL(new Blob([response.data]));
            const link = document.createElement('a');
            link.href = url;
            link.setAttribute('download', filename);
            document.body.appendChild(link);
            link.click();
            link.remove();
            window.URL.revokeObjectURL(url);
        } catch (error) {
            showToast('Failed to download report. Please try again.', 'error');
        }
    };

    const inputClass = "mt-1 block w-full h-[48px] border-gray-300 shadow-sm input-text rounded-[10px] hover:border-black active:border-blue-600 focus:outline-none focus:ring-0 focus:border-black";
    const promotionOptions = promotions.map((promotion) => ({
        ...promotion,
        name: promotion.promo_code ? `${promotion.name} (${promotion.promo_code})` : promotion.name,
    }));

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-gray-800 leading-tight">Reports</h2>}
        >
            <Head title="Reports" />

            <div className="bg-white p-6">
                <div className="grid gap-6 md:grid-cols-2">
                    <div className="border border-secondary-100 rounded-lg shadow-sm p-5">
                        <div className="flex items-center gap-2 mb-4">
                            <img src="/assets/icons/task-square.svg" alt="reports" className="w-5 h-5" />
                            <span className="font-semibold text-lg text-gray-800">Bookings Report</span>
                        </div>
                        <div className="grid gap-4">
                            <div className="grid gap-4 md:grid-cols-2">
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date From
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={bookingFilters.start_date}
                                        onChange={(e) => setBookingFilters(prev => ({ ...prev, start_date: e.target.value }))}
                                    />
                                </div>
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date To
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={bookingFilters.end_date}
                                        onChange={(e) => setBookingFilters(prev => ({ ...prev, end_date: e.target.value }))}
                                    />
                                </div>
                            </div>
                            <CustomSelect
                                label="Service"
                                name="booking_service_id"
                                value={bookingFilters.service_id}
                                onChange={(e) => setBookingFilters(prev => ({ ...prev, service_id: e.target.value }))}
                                options={services}
                                optionText="All services"
                            />
                            <CustomSelect
                                label="Delivery"
                                name="booking_delivery"
                                value={bookingFilters.delivery}
                                onChange={(e) => setBookingFilters(prev => ({ ...prev, delivery: e.target.value }))}
                                options={deliveryOptions}
                                showOption={false}
                            />
                            <div className="flex justify-end">
                                <BlueButton
                                    title={reportButtonTitle(bookingFilters.delivery, 'Bookings')}
                                    width="w-[180px]"
                                    onClick={() => exportReport('bookings', bookingFilters)}
                                />
                            </div>
                        </div>
                    </div>

                    <div className="border border-secondary-100 rounded-lg shadow-sm p-5">
                        <div className="flex items-center gap-2 mb-4">
                            <img src="/assets/icons/task-square.svg" alt="reports" className="w-5 h-5" />
                            <span className="font-semibold text-lg text-gray-800">Promo Code Usage</span>
                        </div>
                        <p className="text-sm text-gray-600 mb-4">
                            Exports promo code bookings by activity date with pax, value, and discount impact.
                        </p>
                        <div className="grid gap-4">
                            <div className="grid gap-4 md:grid-cols-2">
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date From
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={promoFilters.start_date}
                                        onChange={(e) => setPromoFilters(prev => ({ ...prev, start_date: e.target.value }))}
                                    />
                                </div>
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date To
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={promoFilters.end_date}
                                        onChange={(e) => setPromoFilters(prev => ({ ...prev, end_date: e.target.value }))}
                                    />
                                </div>
                            </div>
                            <CustomSelect
                                label="Promo Code"
                                name="promo_code_usage_promotion_id"
                                value={promoFilters.promotion_id}
                                onChange={(e) => setPromoFilters(prev => ({ ...prev, promotion_id: e.target.value }))}
                                options={promotionOptions}
                                optionText="All promo codes"
                            />
                            <CustomSelect
                                label="Service"
                                name="promo_code_usage_service_id"
                                value={promoFilters.service_id}
                                onChange={(e) => setPromoFilters(prev => ({ ...prev, service_id: e.target.value }))}
                                options={services}
                                optionText="All services"
                            />
                            <CustomSelect
                                label="Delivery"
                                name="promo_code_usage_delivery"
                                value={promoFilters.delivery}
                                onChange={(e) => setPromoFilters(prev => ({ ...prev, delivery: e.target.value }))}
                                options={deliveryOptions}
                                showOption={false}
                            />
                            <div className="flex justify-end">
                                <BlueButton
                                    title={reportButtonTitle(promoFilters.delivery, 'Promo Codes')}
                                    width="w-[200px]"
                                    onClick={() => exportReport('promo_code_usage', promoFilters)}
                                />
                            </div>
                        </div>
                    </div>

                    <div className="border border-secondary-100 rounded-lg shadow-sm p-5">
                        <div className="flex items-center gap-2 mb-4">
                            <img src="/assets/icons/task-square.svg" alt="reports" className="w-5 h-5" />
                            <span className="font-semibold text-lg text-gray-800">Franchise Fees</span>
                        </div>
                        <p className="text-sm text-gray-600 mb-4">
                            Monthly activity-date worksheet grouping full rate, complimentary, trade exchange, voucher partner, discount bands, and other custom rates.
                        </p>
                        <div className="grid gap-4">
                            <div className="grid gap-4 md:grid-cols-2">
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date From
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={franchiseFilters.start_date}
                                        onChange={(e) => setFranchiseFilters(prev => ({ ...prev, start_date: e.target.value }))}
                                    />
                                </div>
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date To
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={franchiseFilters.end_date}
                                        onChange={(e) => setFranchiseFilters(prev => ({ ...prev, end_date: e.target.value }))}
                                    />
                                </div>
                            </div>
                            <ServiceCheckboxGroup
                                services={services}
                                selectedIds={franchiseFilters.service_ids}
                                onChange={(serviceIds) => setFranchiseFilters(prev => ({ ...prev, service_ids: serviceIds }))}
                            />
                            <CustomSelect
                                label="Delivery"
                                name="franchise_delivery"
                                value={franchiseFilters.delivery}
                                onChange={(e) => setFranchiseFilters(prev => ({ ...prev, delivery: e.target.value }))}
                                options={deliveryOptions}
                                showOption={false}
                            />
                            <div className="flex justify-end">
                                <BlueButton
                                    title={reportButtonTitle(franchiseFilters.delivery, 'Franchise')}
                                    width="w-[180px]"
                                    onClick={() => exportReport('franchise_fees', franchiseFilters)}
                                />
                            </div>
                        </div>
                    </div>

                    <div className="border border-secondary-100 rounded-lg shadow-sm p-5">
                        <div className="flex items-center gap-2 mb-4">
                            <img src="/assets/icons/task-square.svg" alt="reports" className="w-5 h-5" />
                            <span className="font-semibold text-lg text-gray-800">Wholesaler Usage</span>
                        </div>
                        <p className="text-sm text-gray-600 mb-4">
                            Exports wholesaler bookings by activity date with pax, paid amounts, and the adjustment from rack rate.
                        </p>
                        <div className="grid gap-4">
                            <div className="grid gap-4 md:grid-cols-2">
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date From
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={wholesalerFilters.start_date}
                                        onChange={(e) => setWholesalerFilters(prev => ({ ...prev, start_date: e.target.value }))}
                                    />
                                </div>
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date To
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={wholesalerFilters.end_date}
                                        onChange={(e) => setWholesalerFilters(prev => ({ ...prev, end_date: e.target.value }))}
                                    />
                                </div>
                            </div>
                            <CustomSelect
                                label="Wholesaler"
                                name="wholesaler_usage_wholesaler_id"
                                value={wholesalerFilters.wholesaler_id}
                                onChange={(e) => setWholesalerFilters(prev => ({ ...prev, wholesaler_id: e.target.value }))}
                                options={wholesalers}
                                optionText="All wholesalers"
                            />
                            <CustomSelect
                                label="Service"
                                name="wholesaler_usage_service_id"
                                value={wholesalerFilters.service_id}
                                onChange={(e) => setWholesalerFilters(prev => ({ ...prev, service_id: e.target.value }))}
                                options={services}
                                optionText="All services"
                            />
                            <CustomSelect
                                label="Delivery"
                                name="wholesaler_usage_delivery"
                                value={wholesalerFilters.delivery}
                                onChange={(e) => setWholesalerFilters(prev => ({ ...prev, delivery: e.target.value }))}
                                options={deliveryOptions}
                                showOption={false}
                            />
                            <div className="flex justify-end">
                                <BlueButton
                                    title={reportButtonTitle(wholesalerFilters.delivery, 'Wholesalers')}
                                    width="w-[190px]"
                                    onClick={() => exportReport('wholesaler_usage', wholesalerFilters)}
                                />
                            </div>
                        </div>
                    </div>

                    <div className="border border-secondary-100 rounded-lg shadow-sm p-5">
                        <div className="flex items-center gap-2 mb-4">
                            <img src="/assets/icons/task-square.svg" alt="reports" className="w-5 h-5" />
                            <span className="font-semibold text-lg text-gray-800">Marketing Opt-In</span>
                        </div>
                        <p className="text-sm text-gray-600 mb-4">
                            Exports checked-in guests who opted in to promotional emails and birthday offers.
                        </p>
                        <div className="grid gap-4">
                            <div className="grid gap-4 md:grid-cols-2">
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date From
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={marketingFilters.start_date}
                                        onChange={(e) => setMarketingFilters(prev => ({ ...prev, start_date: e.target.value }))}
                                    />
                                </div>
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date To
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={marketingFilters.end_date}
                                        onChange={(e) => setMarketingFilters(prev => ({ ...prev, end_date: e.target.value }))}
                                    />
                                </div>
                            </div>
                            <CustomSelect
                                label="Service"
                                name="marketing_service_id"
                                value={marketingFilters.service_id}
                                onChange={(e) => setMarketingFilters(prev => ({ ...prev, service_id: e.target.value }))}
                                options={services}
                                optionText="All services"
                            />
                            <CustomSelect
                                label="Delivery"
                                name="marketing_delivery"
                                value={marketingFilters.delivery}
                                onChange={(e) => setMarketingFilters(prev => ({ ...prev, delivery: e.target.value }))}
                                options={deliveryOptions}
                                showOption={false}
                            />
                            <div className="flex justify-end">
                                <BlueButton
                                    title={reportButtonTitle(marketingFilters.delivery, 'Opt-Ins')}
                                    width="w-[180px]"
                                    onClick={() => exportReport('marketing_opt_in', marketingFilters)}
                                />
                            </div>
                        </div>
                    </div>

                    <div className="border border-secondary-100 rounded-lg shadow-sm p-5">
                        <div className="flex items-center gap-2 mb-4">
                            <img src="/assets/icons/task-square.svg" alt="reports" className="w-5 h-5" />
                            <span className="font-semibold text-lg text-gray-800">Payments Report</span>
                        </div>
                        <div className="grid gap-4">
                            <div className="grid gap-4 md:grid-cols-2">
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Payment Date From
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={paymentFilters.start_date}
                                        onChange={(e) => setPaymentFilters(prev => ({ ...prev, start_date: e.target.value }))}
                                    />
                                </div>
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Payment Date To
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={paymentFilters.end_date}
                                        onChange={(e) => setPaymentFilters(prev => ({ ...prev, end_date: e.target.value }))}
                                    />
                                </div>
                            </div>
                            <CustomSelect
                                label="Service"
                                name="payment_service_id"
                                value={paymentFilters.service_id}
                                onChange={(e) => setPaymentFilters(prev => ({ ...prev, service_id: e.target.value }))}
                                options={services}
                                optionText="All services"
                            />
                            <CustomSelect
                                label="Payment Method"
                                name="type_payment_id"
                                value={paymentFilters.type_payment_id}
                                onChange={(e) => setPaymentFilters(prev => ({ ...prev, type_payment_id: e.target.value }))}
                                options={paymentTypes}
                                optionText="All methods"
                            />
                            <CustomSelect
                                label="Delivery"
                                name="payment_delivery"
                                value={paymentFilters.delivery}
                                onChange={(e) => setPaymentFilters(prev => ({ ...prev, delivery: e.target.value }))}
                                options={deliveryOptions}
                                showOption={false}
                            />
                            <div className="flex justify-end">
                                <BlueButton
                                    title={reportButtonTitle(paymentFilters.delivery, 'Payments')}
                                    width="w-[180px]"
                                    onClick={() => exportReport('payments', paymentFilters)}
                                />
                            </div>
                        </div>
                    </div>

                    {canViewGiftVoucherSales && (
                        <div className="border border-secondary-100 rounded-lg shadow-sm p-5">
                            <div className="flex items-center gap-2 mb-4">
                                <img src="/assets/icons/task-square.svg" alt="" className="w-5 h-5" />
                                <span className="font-semibold text-lg text-gray-800">Online Gift Voucher Sales</span>
                            </div>
                            <p className="text-sm text-gray-600 mb-4">
                                Shows paid online gift vouchers by payment date, including vouchers that have been redeemed.
                            </p>
                            <div className="grid gap-4">
                                <div className="grid gap-4 md:grid-cols-2">
                                    <div>
                                        <label htmlFor="gift_voucher_start_date" className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                            Payment Date From
                                        </label>
                                        <input
                                            id="gift_voucher_start_date"
                                            type="date"
                                            className={inputClass}
                                            value={giftVoucherFilters.start_date}
                                            onChange={(e) => setGiftVoucherFilters(prev => ({ ...prev, start_date: e.target.value }))}
                                        />
                                    </div>
                                    <div>
                                        <label htmlFor="gift_voucher_end_date" className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                            Payment Date To
                                        </label>
                                        <input
                                            id="gift_voucher_end_date"
                                            type="date"
                                            className={inputClass}
                                            value={giftVoucherFilters.end_date}
                                            onChange={(e) => setGiftVoucherFilters(prev => ({ ...prev, end_date: e.target.value }))}
                                        />
                                    </div>
                                </div>
                                <CustomSelect
                                    label="Delivery"
                                    name="gift_voucher_delivery"
                                    value={giftVoucherFilters.delivery}
                                    onChange={(e) => setGiftVoucherFilters(prev => ({ ...prev, delivery: e.target.value }))}
                                    options={deliveryOptions.filter(option => option.id !== 'email')}
                                    showOption={false}
                                />
                                <div className="flex justify-end">
                                    <BlueButton
                                        title={reportButtonTitle(giftVoucherFilters.delivery, 'Gift Voucher Sales')}
                                        width="w-[220px]"
                                        onClick={() => exportReport('online_gift_voucher_sales', giftVoucherFilters)}
                                    />
                                </div>
                            </div>
                        </div>
                    )}

                    <div className="border border-secondary-100 rounded-lg shadow-sm p-5">
                        <div className="flex items-center gap-2 mb-4">
                            <img src="/assets/icons/task-square.svg" alt="reports" className="w-5 h-5" />
                            <span className="font-semibold text-lg text-gray-800">Check-in / Manifest</span>
                        </div>
                        <div className="grid gap-4">
                            <div className="grid gap-4 md:grid-cols-2">
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date From
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={manifestFilters.start_date}
                                        onChange={(e) => setManifestFilters(prev => ({ ...prev, start_date: e.target.value }))}
                                    />
                                </div>
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date To
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={manifestFilters.end_date}
                                        onChange={(e) => setManifestFilters(prev => ({ ...prev, end_date: e.target.value }))}
                                    />
                                </div>
                            </div>
                            <CustomSelect
                                label="Service"
                                name="manifest_service_id"
                                value={manifestFilters.service_id}
                                onChange={(e) => setManifestFilters(prev => ({ ...prev, service_id: e.target.value }))}
                                options={services}
                                optionText="All services"
                            />
                            <div className="grid gap-2 md:grid-cols-4">
                                <CustomCheckbox
                                    label="Group Type"
                                    name="include_group_type"
                                    checked={manifestFilters.include_group_type}
                                    onChange={(name, checked) => setManifestFilters(prev => ({ ...prev, [name]: checked }))}
                                />
                                <CustomCheckbox
                                    label="Nationality"
                                    name="include_nationality"
                                    checked={manifestFilters.include_nationality}
                                    onChange={(name, checked) => setManifestFilters(prev => ({ ...prev, [name]: checked }))}
                                />
                                <CustomCheckbox
                                    label="Parent / Guardian"
                                    name="include_guardian"
                                    checked={manifestFilters.include_guardian}
                                    onChange={(name, checked) => setManifestFilters(prev => ({ ...prev, [name]: checked }))}
                                />
                                <CustomCheckbox
                                    label="Referral Captured"
                                    name="include_referral"
                                    checked={manifestFilters.include_referral}
                                    onChange={(name, checked) => setManifestFilters(prev => ({ ...prev, [name]: checked }))}
                                />
                                <CustomCheckbox
                                    label="Gender"
                                    name="include_gender"
                                    checked={manifestFilters.include_gender}
                                    onChange={(name, checked) => setManifestFilters(prev => ({ ...prev, [name]: checked }))}
                                />
                                <CustomCheckbox
                                    label="Medical"
                                    name="include_medical"
                                    checked={manifestFilters.include_medical}
                                    onChange={(name, checked) => setManifestFilters(prev => ({ ...prev, [name]: checked }))}
                                />
                                <CustomCheckbox
                                    label="Medical Details"
                                    name="include_medical_detail"
                                    checked={manifestFilters.include_medical_detail}
                                    onChange={(name, checked) => setManifestFilters(prev => ({ ...prev, [name]: checked }))}
                                />
                                <CustomCheckbox
                                    label="Fit To Walk"
                                    name="include_fitness"
                                    checked={manifestFilters.include_fitness}
                                    onChange={(name, checked) => setManifestFilters(prev => ({ ...prev, [name]: checked }))}
                                />
                                <CustomCheckbox
                                    label="Pregnancy"
                                    name="include_pregnancy"
                                    checked={manifestFilters.include_pregnancy}
                                    onChange={(name, checked) => setManifestFilters(prev => ({ ...prev, [name]: checked }))}
                                />
                                <CustomCheckbox
                                    label="Show Duplicate Check-ins"
                                    name="include_duplicate_checkins"
                                    checked={manifestFilters.include_duplicate_checkins}
                                    onChange={(name, checked) => setManifestFilters(prev => ({ ...prev, [name]: checked }))}
                                />
                            </div>
                            <CustomSelect
                                label="Delivery"
                                name="manifest_delivery"
                                value={manifestFilters.delivery}
                                onChange={(e) => setManifestFilters(prev => ({ ...prev, delivery: e.target.value }))}
                                options={deliveryOptions}
                                showOption={false}
                            />
                            <div className="flex justify-end">
                                <BlueButton
                                    title={reportButtonTitle(manifestFilters.delivery, 'Manifest')}
                                    width="w-[180px]"
                                    onClick={() => exportReport('checkin_manifest', manifestFilters)}
                                />
                            </div>
                        </div>
                    </div>

                    <div className="border border-secondary-100 rounded-lg shadow-sm p-5">
                        <div className="flex items-center gap-2 mb-4">
                            <img src="/assets/icons/task-square.svg" alt="reports" className="w-5 h-5" />
                            <span className="font-semibold text-lg text-gray-800">Booking Adjustment</span>
                        </div>
                        <div className="grid gap-4">
                            <div className="grid gap-4 md:grid-cols-2">
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date From
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={adjustmentFilters.start_date}
                                        onChange={(e) => setAdjustmentFilters(prev => ({ ...prev, start_date: e.target.value }))}
                                    />
                                </div>
                                <div>
                                    <label className="text-[#161618] font-poppins text-[12px] font-normal leading-[130%]">
                                        Activity Date To
                                    </label>
                                    <input
                                        type="date"
                                        className={inputClass}
                                        value={adjustmentFilters.end_date}
                                        onChange={(e) => setAdjustmentFilters(prev => ({ ...prev, end_date: e.target.value }))}
                                    />
                                </div>
                            </div>
                            <CustomSelect
                                label="Service"
                                name="adjustment_service_id"
                                value={adjustmentFilters.service_id}
                                onChange={(e) => setAdjustmentFilters(prev => ({ ...prev, service_id: e.target.value }))}
                                options={services}
                                optionText="All services"
                            />
                            <CustomSelect
                                label="Delivery"
                                name="adjustment_delivery"
                                value={adjustmentFilters.delivery}
                                onChange={(e) => setAdjustmentFilters(prev => ({ ...prev, delivery: e.target.value }))}
                                options={deliveryOptions}
                                showOption={false}
                            />
                            <div className="flex justify-end">
                                <BlueButton
                                    title={reportButtonTitle(adjustmentFilters.delivery, 'Adjustments')}
                                    width="w-[180px]"
                                    onClick={() => exportReport('booking_adjustment', adjustmentFilters)}
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
