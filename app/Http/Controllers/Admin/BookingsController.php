<?php

namespace App\Http\Controllers\Admin;

use App\Services\BookingBoardVersion;
use App\Http\Controllers\Controller;
use App\Http\Requests\MassDestroyBookingRequest;
use App\Http\Requests\StoreBookingRequest;
use App\Http\Requests\UpdateBookingRequest;
use App\Mail\BookingMail;
use App\Models\Alert;
use App\Models\Booking;
use App\Models\BookingDetail;
use App\Models\BookingExtra;
use App\Models\BookingFee;
use App\Models\BookingInfo;
use App\Models\BookingInventory;
use App\Models\BookingItem;
use App\Models\BookingNote;
use App\Models\BookingPayment;
use App\Models\Closeout;
use App\Models\Email;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\Customer;
use App\Models\CustomerIndemnityDocument;
use App\Models\Discount;
use App\Models\Inventory;
use App\Models\InventoryOverride;
use App\Models\InventorySlotRange;
use App\Models\InventoryTimeSlot;
use App\Models\InventoryTypeDay;
use App\Models\Promotion;
use App\Models\QuestionAnswer;
use App\Models\Season;
use App\Models\Service;
use App\Models\TypeAffiliate;
use App\Models\TypeLocation;
use App\Models\TypeReferral;
use App\Models\User;
use App\Models\Voucher;
use App\Models\Wholesaler;
use App\Models\WholesalerBooking;
use App\Models\WholesalerRate;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Gate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Str;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\URL;
use App\Mail\InvoiceMail;
use App\Mail\MessageGuestMail;
use App\Models\BoardingPassTemplate;
use App\Models\BookingDiscount;
use App\Models\BookingPriceLine;
use App\Models\BookingPricing;
use App\Models\BookingVoucher;
use App\Models\Continent;
use App\Models\File;
use App\Models\GiftVoucher;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceTemplate;
use App\Models\TypeInvoice;
use App\Models\Questionnaire;
use App\Models\State;
use App\Models\GatewayLog;
use App\Models\Team;
use App\Services\Calendar\ServiceCalendarBuilder;
use App\Models\TypeAlert;
use App\Models\TypeBooking;
use App\Models\TypeConfirmation;
use App\Models\TypeGroup;
use App\Models\LookupItem;
use App\Models\QuestionSite;
use App\Services\PricingService;
use App\Services\EmailDispatchService;
use App\Services\RendererService;
use Barryvdh\DomPDF\Facade\Pdf;
use Spatie\Browsershot\Browsershot;

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class BookingsController extends Controller
{
    private function validateSlotCapacity($service, string $bookingDate, int $inventoryTimeSlotId, int $requestedPax, int $teamId, ?int $excludeBookingItemId = null, bool $includeSameTimeSlots = false): void
    {
        if (!$service) {
            return;
        }

        $slot = InventoryTimeSlot::find($inventoryTimeSlotId);
        $inventoryId = $slot?->inventory_id;
        $overrideCapacity = null;
        if ($inventoryId) {
            $overrideCapacity = InventorySlotRange::where('inventory_id', $inventoryId)
                ->where('time_slot_id', $inventoryTimeSlotId)
                ->whereDate('start_date', '<=', $bookingDate)
                ->whereDate('end_date', '>=', $bookingDate)
                ->value('capacity_override');
        }

        if ($overrideCapacity === null && $service->capacity === null) {
            return;
        }

        $matchingSlotIds = $includeSameTimeSlots && $inventoryId
            ? InventoryTimeSlot::withTrashed()->where('inventory_id', $inventoryId)
                ->where('start_time', $slot->start_time)->select('id')
            : [$inventoryTimeSlotId];
        $bookedQuery = BookingInventory::whereDate('date', $bookingDate)
            ->whereIn('inventory_time_slot_id', $matchingSlotIds)
            ->whereHas('booking_item', function ($query) use ($service, $teamId, $excludeBookingItemId) {
                $query->where('service_id', $service->id)
                    ->where('team_id', $teamId)
                    ->whereHas('booking', fn ($query) => $query->operational());
                if ($excludeBookingItemId) {
                    $query->where('id', '!=', $excludeBookingItemId);
                }
            });

        $booked = (int) $bookedQuery->sum('pax');
        $capacity = $overrideCapacity !== null ? (int) $overrideCapacity : (int) $service->capacity;
        $remaining = $capacity - $booked;

        if ($remaining < $requestedPax) {
            throw ValidationException::withMessages([
                'start_time' => "Selected time slot does not have enough capacity. Available capacity: {$remaining}.",
            ]);
        }
    }

    private function isSameOrReducedBookingSlot(BookingItem $bookingItem, string $bookingDate, int $inventoryTimeSlotId, int $requestedPax, int $serviceId): bool
    {
        $bookingInventory = $bookingItem->booking_inventory;
        if (!$bookingInventory) {
            return false;
        }

        $currentDate = $bookingInventory->getRawOriginal('date') ?: $bookingInventory->date;
        if (!$currentDate) {
            return false;
        }

        $currentPax = (int) ($bookingInventory->adults ?? $bookingItem->pax_adults ?? 0)
            + (int) ($bookingInventory->children ?? $bookingItem->pax_children ?? 0);

        return (int) $bookingItem->service_id === $serviceId
            && Carbon::parse($currentDate)->toDateString() === Carbon::parse($bookingDate)->toDateString()
            && (int) $bookingInventory->inventory_time_slot_id === $inventoryTimeSlotId
            && $requestedPax <= $currentPax;
    }

    private function assertWholesalerRateExists(?int $wholesalerId, int $seasonId, int $serviceId, ?string $activityDate = null, ?int $wholesalerRateId = null, bool $allowHistoricalExplicitRate = false): void
    {
        if (!$wholesalerId) {
            return;
        }

        $baseQuery = WholesalerRate::where('wholesaler_id', $wholesalerId)
            ->where('season_id', $seasonId)
            ->where('service_id', $serviceId)
            ->where('team_id', auth()->user()->team_id)
            ->whereHas('wholesaler');

        if ($wholesalerRateId) {
            $explicitQuery = (clone $baseQuery)->whereKey($wholesalerRateId);
            if (!$allowHistoricalExplicitRate) {
                $activityDate = $activityDate ?: now()->toDateString();
                $explicitQuery
                    ->where('is_active', true)
                    ->where(function ($query) use ($activityDate) {
                        $query->whereNull('effective_from')
                            ->orWhereDate('effective_from', '<=', $activityDate);
                    })
                    ->where(function ($query) use ($activityDate) {
                        $query->whereNull('effective_to')
                            ->orWhereDate('effective_to', '>=', $activityDate);
                    });
            }

            $exists = $explicitQuery->exists();
            if (!$exists) {
                throw ValidationException::withMessages([
                    'wholesaler_rate_id' => 'The selected wholesaler rate is not valid for this wholesaler, service, season, and date.',
                ]);
            }

            return;
        }

        $activityDate = $activityDate ?: now()->toDateString();
        $validCount = $baseQuery
            ->where('is_active', true)
            ->where(function ($query) use ($activityDate) {
                $query->whereNull('effective_from')
                    ->orWhereDate('effective_from', '<=', $activityDate);
            })
            ->where(function ($query) use ($activityDate) {
                $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $activityDate);
            })
            ->count();

        if ($validCount < 1) {
            throw ValidationException::withMessages([
                'wholesaler_id' => 'The selected wholesaler does not have rates for this season/date. Please choose another rate or recalculate from rack.',
            ]);
        }

        if ($validCount > 1) {
            throw ValidationException::withMessages([
                'wholesaler_rate_id' => 'More than one wholesaler rate is valid for this date. Please choose the exact rate.',
            ]);
        }
    }

    private function shouldSendBookingDocument(int $teamId, bool $autoSetting, bool $explicitRequest): bool
    {
        return app(EmailDispatchService::class)->shouldSendBookingDocument($teamId, $autoSetting, $explicitRequest);
    }

    private function logAudit(
        string $description,
        Booking $booking,
        ?BookingItem $bookingItem = null,
        array $properties = [],
        bool $logBooking = true,
        bool $logBookingItem = true
    ): void {
        $payload = [
            'description' => $description,
            'user_id' => auth()->id(),
            'properties' => json_encode($properties),
            'host' => request()->ip(),
        ];

        if ($logBooking) {
            AuditLog::create(array_merge($payload, [
                'subject_type' => Booking::class,
                'subject_id' => $booking->id,
            ]));
        }

        if ($logBookingItem && $bookingItem) {
            AuditLog::create(array_merge($payload, [
                'subject_type' => BookingItem::class,
                'subject_id' => $bookingItem->id,
            ]));
        }
    }

    protected function assertPricingMatches(float $frontendTotal, float $serverTotal): void
    {
        $tolerance = 0.01;
        if (abs($frontendTotal - $serverTotal) > $tolerance) {
            if (config('app.debug')) {
                $discountLines = request()->input('discount_lines', []);
                Log::warning('Booking pricing mismatch', [
                    'frontend_total' => $frontendTotal,
                    'server_total' => $serverTotal,
                    'delta' => round($frontendTotal - $serverTotal, 2),
                    'service_id' => request()->input('service_id'),
                    'season_id' => request()->input('season_id'),
                    'booking_date' => request()->input('booking_date'),
                    'start_time' => data_get(request()->input('selected_slot'), 'time') ?? request()->input('start_time'),
                    'promoCode' => request()->input('promoCode'),
                    'invoice_discount_id' => request()->input('invoice_discount_id'),
                    'discount_lines_count' => is_array($discountLines) ? count($discountLines) : null,
                    'discount_lines' => collect(is_array($discountLines) ? $discountLines : [])
                        ->map(fn ($line) => [
                            'type' => $line['type'] ?? null,
                            'count' => $line['count'] ?? null,
                            'discount_id' => $line['discount_id'] ?? null,
                        ])
                        ->values()
                        ->all(),
                    'is_wholesaler' => request()->boolean('is_wholesaler'),
                    'wholesaler_id' => request()->input('wholesaler_id'),
                    'override_rates' => request()->boolean('override_rates'),
                ]);
            }
            throw ValidationException::withMessages([
                'booking_total' => 'Pricing mismatch. Please recalculate the totals and try again.',
            ]);
        }
    }

    private function isPrepaidWholesalerVoucher(array $pricing): bool
    {
        return (bool) data_get($pricing, 'applied_wholesaler_rate.is_prepaid_voucher', false);
    }

    private function appliedWholesalerRateId(array $pricing): ?int
    {
        $rateId = data_get($pricing, 'applied_wholesaler_rate.id');

        return $rateId ? (int) $rateId : null;
    }

    private function refreshBookingPaymentTotals(Booking $booking, ?float $grandTotal = null, array $extra = []): void
    {
        $booking->load('booking_items.booking_fee');

        $total = $grandTotal ?? round((float) $booking->booking_items->sum(fn ($item) => (float) ($item->booking_fee?->tot_amount ?? 0)), 2);
        $paid = round((float) $booking->booking_items->sum(fn ($item) => (float) ($item->booking_fee?->tot_paid ?? 0)), 2);

        $booking->update(array_merge([
            'grand_tot_due' => round($total, 2),
            'tot_paid' => $paid,
            'status_payment_id' => $total > 0 && $paid >= round($total, 2) ? 2 : 1,
        ], $extra));
    }


    private function syncBookingPriceLines(
        BookingItem $bookingItem,
        array $pricing,
        ?string $activityDate,
        ?string $activityTime,
        array $context = []
    ): void {
        $teamId = (int) ($context['team_id'] ?? $bookingItem->team_id ?? auth()->user()?->team_id);
        $promo = $pricing['applied_promotion'] ?? null;
        $promoId = $promo['id'] ?? ($context['promotion_id'] ?? null);
        $promoLabel = trim(($promo['name'] ?? 'Promotion') . (!empty($promo['promo_code']) ? ' (' . $promo['promo_code'] . ')' : ''));
        $invoiceDiscountId = $context['invoice_discount_id'] ?? null;
        $wholesalerId = $context['wholesaler_id'] ?? null;
        $wholesalerRateId = $context['wholesaler_rate_id'] ?? data_get($pricing, 'applied_wholesaler_rate.id');
        $prepaidWholesalerVoucher = (bool) ($context['is_prepaid_wholesaler_voucher'] ?? data_get($pricing, 'applied_wholesaler_rate.is_prepaid_voucher', false));
        $overrideRates = (bool) ($context['override_rates'] ?? false);
        $discountLabels = collect($pricing['applied_discounts'] ?? [])
            ->filter(fn ($discount) => !empty($discount['id']))
            ->mapWithKeys(fn ($discount) => [(int) $discount['id'] => $discount['name'] ?? 'Discount']);

        $bookingItem->price_lines()->delete();

        foreach (($pricing['line_items'] ?? []) as $line) {
            $count = (int) ($line['count'] ?? 0);
            if ($count <= 0) {
                continue;
            }

            $baseRate = round((float) ($line['base_rate'] ?? 0), 2);
            $finalRate = round((float) ($line['final_rate'] ?? 0), 2);
            $lineDiscountId = $line['discount_id'] ?? null;
            $label = $line['adjustment_label'] ?? null;
            $sourceType = $line['source_type'] ?? null;
            $sourceId = $line['source_id'] ?? null;

            if (!$sourceType) {
                if ($overrideRates) {
                    $sourceType = 'override';
                    $label = $label ?: 'Override rate';
                } elseif ($lineDiscountId || $invoiceDiscountId) {
                    $sourceType = 'discount';
                    $sourceId = $lineDiscountId ?: $invoiceDiscountId;
                    $label = $label ?: ($discountLabels[(int) $sourceId] ?? 'Discount');
                } elseif ($promo && ($label || abs($finalRate - $baseRate) > 0.00001)) {
                    $sourceType = 'promotion';
                    $sourceId = $promoId;
                    $label = $label ?: $promoLabel;
                } elseif ($wholesalerId) {
                    $sourceType = 'wholesaler';
                    $sourceId = $wholesalerId;
                    $label = $label ?: 'Wholesaler rate';
                } else {
                    $sourceType = 'rack';
                }
            }

            BookingPriceLine::create([
                'booking_id' => $bookingItem->booking_id,
                'booking_item_id' => $bookingItem->id,
                'team_id' => $teamId,
                'activity_date' => $activityDate,
                'activity_time' => $activityTime,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'pax_type' => $line['type'] ?? 'adult',
                'count' => $count,
                'base_rate' => $baseRate,
                'final_rate' => $finalRate,
                'line_total' => round((float) ($line['line_total'] ?? ($finalRate * $count)), 2),
                'label' => $label,
                'meta' => array_filter([
                    'override_reason' => $context['override_reason'] ?? null,
                    'promo_code' => $promo['promo_code'] ?? null,
                    'wholesaler_rate_id' => $wholesalerRateId,
                    'is_prepaid_wholesaler_voucher' => $prepaidWholesalerVoucher ?: null,
                    'pricing_total' => $pricing['total_price'] ?? null,
                ], fn ($value) => $value !== null && $value !== ''),
            ]);
        }
    }

    private function buildRateBreakdown(BookingItem $bookingItem): array
    {
        if (!$bookingItem->relationLoaded('price_lines')) {
            $bookingItem->load('price_lines');
        }

        $priceLines = $bookingItem->price_lines?->filter(fn ($line) => (int) ($line->count ?? 0) > 0)->values() ?? collect();
        if ($priceLines->isNotEmpty()) {
            $lines = $priceLines->map(function ($line) {
                $baseRate = (float) ($line->base_rate ?? 0);
                $finalRate = (float) ($line->final_rate ?? 0);
                return [
                    'type' => $line->pax_type,
                    'label' => ucfirst($line->pax_type),
                    'count' => (int) $line->count,
                    'rate' => round($finalRate, 2),
                    'base_rate' => round($baseRate, 2),
                    'final_rate' => round($finalRate, 2),
                    'total' => round((float) ($line->line_total ?? ($finalRate * $line->count)), 2),
                    'adjustment_label' => $line->source_type === 'rack' ? null : ($line->label ?: ucfirst($line->source_type)),
                    'saving' => round(max(0, $baseRate - $finalRate) * (int) $line->count, 2),
                ];
            })->values();

            $sourceType = $priceLines->first(fn ($line) => $line->source_type !== 'rack')?->source_type ?? 'rack';
            $sourceLabel = $priceLines->first(fn ($line) => $line->source_type !== 'rack')?->label;
            $sourceLabel = $sourceLabel ?: match ($sourceType) {
                'promotion' => 'Promotion applied',
                'discount' => 'Discount applied',
                'wholesaler' => 'Wholesaler rate',
                'override' => 'Override rate',
                default => 'Rack rate',
            };

            $bookingTotal = round((float) ($bookingItem->booking_fee?->tot_amount ?? $lines->sum('total')), 2);
            $paid = round((float) ($bookingItem->booking_fee?->tot_paid ?? 0), 2);

            return [
                'source_type' => $sourceType,
                'source_label' => $sourceLabel,
                'pax' => [
                    'adult' => (int) ($bookingItem->pax_adults ?? 0),
                    'child' => (int) ($bookingItem->pax_children ?? 0),
                    'guide' => (int) ($bookingItem->pax_guides ?? 0),
                ],
                'rates' => [
                    'adult' => round((float) ($bookingItem->price_adult ?? 0), 2),
                    'child' => round((float) ($bookingItem->price_child ?? 0), 2),
                    'guide' => round((float) ($bookingItem->price_guide ?? 0), 2),
                ],
                'lines' => $lines->all(),
                'computed_total' => round($lines->sum('total'), 2),
                'booking_total' => $bookingTotal,
                'paid' => $paid,
                'due' => round($bookingTotal - $paid, 2),
            ];
        }

        $discountItems = $bookingItem->booking?->booking_discounts
            ?->filter(fn($discount) => empty($discount->booking_item_id) || (int) $discount->booking_item_id === (int) $bookingItem->id)
            ->flatMap(fn($discount) => $discount->booking_discount_items ?? collect())
            ->filter()
            ->values() ?? collect();

        $types = [
            'adult' => [
                'label' => 'Adult',
                'count' => (int) ($bookingItem->pax_adults ?? 0),
                'rate' => (float) ($bookingItem->price_adult ?? 0),
            ],
            'child' => [
                'label' => 'Child',
                'count' => (int) ($bookingItem->pax_children ?? 0),
                'rate' => (float) ($bookingItem->price_child ?? 0),
            ],
            'guide' => [
                'label' => 'Guide',
                'count' => (int) ($bookingItem->pax_guides ?? 0),
                'rate' => (float) ($bookingItem->price_guide ?? 0),
            ],
        ];

        $lines = [];
        $computedTotal = 0.0;

        foreach ($types as $type => $meta) {
            if ($meta['count'] <= 0) {
                continue;
            }

            $typeDiscountItems = $discountItems->where('pax_type', $type)->values();
            $discountedCount = (int) $typeDiscountItems->sum('count');
            $rackCount = max(0, $meta['count'] - $discountedCount);

            if ($rackCount > 0) {
                $lineTotal = round($rackCount * $meta['rate'], 2);
                $computedTotal += $lineTotal;
                $lines[] = [
                    'type' => $type,
                    'label' => $meta['label'],
                    'count' => $rackCount,
                    'rate' => round($meta['rate'], 2),
                    'base_rate' => round($meta['rate'], 2),
                    'final_rate' => round($meta['rate'], 2),
                    'total' => $lineTotal,
                    'adjustment_label' => null,
                    'saving' => 0,
                ];
            }

            foreach ($typeDiscountItems as $discountItem) {
                $count = (int) ($discountItem->count ?? 0);
                if ($count <= 0) {
                    continue;
                }

                $baseRate = (float) ($discountItem->base_rate ?? $meta['rate']);
                $finalRate = (float) ($discountItem->final_rate ?? $meta['rate']);
                $lineTotal = round($count * $finalRate, 2);
                $computedTotal += $lineTotal;

                $lines[] = [
                    'type' => $type,
                    'label' => $meta['label'],
                    'count' => $count,
                    'rate' => round($finalRate, 2),
                    'base_rate' => round($baseRate, 2),
                    'final_rate' => round($finalRate, 2),
                    'total' => $lineTotal,
                    'adjustment_label' => $discountItem->discount?->name ?? 'Discount',
                    'saving' => round(max(0, $baseRate - $finalRate) * $count, 2),
                ];
            }
        }

        $sourceType = 'rack';
        $sourceLabel = 'Rack rate';
        if ($bookingItem->promotion) {
            $sourceType = 'promotion';
            $sourceLabel = trim(($bookingItem->promotion->name ?? 'Promotion') . ' ' . (($bookingItem->promotion->promo_code ?? '') ? '(' . $bookingItem->promotion->promo_code . ')' : ''));
        } elseif ($discountItems->isNotEmpty()) {
            $sourceType = 'discount';
            $sourceLabel = 'Discount applied';
        } elseif ($bookingItem->wholesaler) {
            $sourceType = 'wholesaler';
            $sourceLabel = $bookingItem->wholesaler->name ?? 'Wholesaler rate';
        }

        $bookingTotal = round((float) ($bookingItem->booking_fee?->tot_amount ?? $computedTotal), 2);
        $paid = round((float) ($bookingItem->booking_fee?->tot_paid ?? 0), 2);

        return [
            'source_type' => $sourceType,
            'source_label' => $sourceLabel,
            'pax' => [
                'adult' => $types['adult']['count'],
                'child' => $types['child']['count'],
                'guide' => $types['guide']['count'],
            ],
            'rates' => [
                'adult' => round($types['adult']['rate'], 2),
                'child' => round($types['child']['rate'], 2),
                'guide' => round($types['guide']['rate'], 2),
            ],
            'lines' => $lines,
            'computed_total' => round($computedTotal, 2),
            'booking_total' => $bookingTotal,
            'paid' => $paid,
            'due' => round($bookingTotal - $paid, 2),
        ];
    }

    // Match bookings:expire-unpaid-front. Both admin screens preload booking_payments.
    private function paymentWindows(iterable $bookings, int $teamId): array
    {
        $pending = collect($bookings)->filter(fn (Booking $booking) =>
            (int) $booking->team_id === $teamId && ! $booking->trashed()
            && $booking->session_id !== null && $booking->user_id === null
            && (int) $booking->status_payment_id === 1 && (float) $booking->tot_paid === 0.0
            && $booking->payment_window_expired_at === null
            && ! $booking->booking_payments->contains('status_payment_id', 2)
        )->keyBy('id');
        if ($pending->isEmpty()) {
            return [];
        }

        $hours = (int) (Team::whereKey($teamId)->value('frontend_unpaid_booking_expiry_hours') ?? 3);
        $timed = $pending->whereNull('payment_window_restored_at');
        $submits = $hours > 0 && $timed->isNotEmpty()
            ? GatewayLog::whereIn('booking_id', $timed->keys())
                ->where('event', 'submit')->groupBy('booking_id')
                ->selectRaw('booking_id, MAX(created_at) AS last_submit')->pluck('last_submit', 'booking_id')
            : collect();

        return $pending->map(function (Booking $booking) use ($hours, $submits) {
            if ($booking->payment_window_restored_at !== null) {
                return ['staff_managed' => true, 'expires_at' => null];
            }
            if ($hours <= 0) {
                return null;
            }

            $submitted = $submits->get($booking->id);
            $from = $submitted ? Carbon::parse($submitted) : $booking->created_at->copy();

            return [
                'staff_managed' => false,
                'expires_at' => $from->setTimezone('Africa/Johannesburg')->addHours($hours)->toIso8601String(),
            ];
        })->all();
    }

    public function index(Request $request)
    {

        abort_if(Gate::denies('bookings_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $teamId = auth()->user()->team_id;
        // Capture before reading rows so a concurrent save is visible on the next check.
        $boardVersion = BookingBoardVersion::current((int) $teamId);
        // Keep the existing query parameter for bookmarked URLs, but treat it as
        // the deliberate inactive-record view for both cancelled and expired bookings.
        $includeInactive = $request->boolean('include_cancelled');
        // Board visibility controls generated empty slots/filter options only.
        // Existing bookings must remain visible even when their service is hidden from empty-slot operations.
        $visibleServiceIds = Service::where('team_id', $teamId)
            ->where('show_on_admin_bookings', true)
            ->pluck('id');
        //$bookings = Booking::all();
        // dd(auth()->user()->team_id);

        //$bookings->load("booking_payments");
        //echo $bookings;
        $bookingsQuery = Booking::with([
            'booking_payments',
        ])
            ->where('team_id', $teamId);

        if ($includeInactive) {
            $bookingsQuery->withTrashed();
        } else {
            $bookingsQuery->operational();
        }

        $paymentWindows = $this->paymentWindows($bookingsQuery->get(), (int) $teamId);

        $bookingItemRelations = [
            'booking' => function ($query) use ($includeInactive) {
                if ($includeInactive) {
                    $query->withTrashed();
                }
                $query->with('files', 'booking_discounts.booking_discount_items.discount');
            },
            'customers.nationality:id,name,nationality',
            'customer_manifests',
            'booking_detail',
            'booking_fee',
            'booking_inventory' => function ($query) use ($includeInactive) {
                if ($includeInactive) {
                    $query->withTrashed();
                }
            },
            'booking_inventory.inventory_time_slot',
            'service',
            'season',
            'promotion',
            'wholesaler',
            'price_lines',
        ];

        $bookingItemsQuery = BookingItem::with($bookingItemRelations)
            ->where('team_id', $teamId)
            ->whereHas('booking', function ($query) use ($includeInactive) {
                if ($includeInactive) {
                    $query->withTrashed();
                } else {
                    $query->operational();
                }
            });

        if ($includeInactive) {
            $bookingItemsQuery->withTrashed();
        }

        $booking_items = $bookingItemsQuery->get();
        //dd($booking_items);
        $services = Service::with([
            'seasons',
            'seasons.inventory.inventory_type_days',
            'seasons.inventory.inventory_time_slots',
            'seasons.inventory.inventory_slot_ranges',
        ])
            ->whereIn('id', $visibleServiceIds)
            ->orderBy('name')
            ->get();

        $vatLookup = LookupItem::findDefaultForTeam('vat_rate', $teamId);
        $vatMultiplier = $vatLookup?->multiplier ?? 1.15;

        $linkedActivitiesByBookingId = $booking_items
            ->groupBy('booking_id')
            ->map(function ($items) {
                return $items->map(function ($item) {
                    $timeSlot = $item->booking_inventory?->inventory_time_slot;
                    return [
                        'id' => $item->booking?->id,
                        'booking_item_id' => $item->id,
                        'reference' => $item->booking?->reference,
                        'service' => $item->service?->name,
                        'booking_date' => $item->booking_inventory?->date,
                        'time_start' => $timeSlot?->start_time,
                        'bookingPax' => $item->booking_inventory?->pax ?? 0,
                        'price' => round((float) ($item->booking_fee?->tot_amount ?? 0), 2),
                    ];
                })->values();
            });

        $formatted = $booking_items->map(function ($booking_item) use ($vatMultiplier, $linkedActivitiesByBookingId, $paymentWindows) {
            try {
                if (!$booking_item?->booking || !$booking_item?->booking_inventory || !$booking_item?->service) {
                    return null;
                }

                $price = $booking_item?->booking_fee?->tot_amount ?? 0;
                $paid = $booking_item?->booking_fee?->tot_paid ?? 0;
                $due = $price - $paid;
                $service = $booking_item->service ?? Service::find($booking_item->service_id);
                $timeSlot = $booking_item->booking_inventory?->inventory_time_slot
                    ?? InventoryTimeSlot::find($booking_item->booking_inventory?->inventory_time_slot_id);
                $bookingDate = $booking_item->booking_inventory?->getRawOriginal('date');
                $capacityOverride = null;
                if ($bookingDate && $timeSlot?->inventory_id && $timeSlot?->id) {
                    $capacityOverride = InventorySlotRange::where('inventory_id', $timeSlot->inventory_id)
                        ->where('time_slot_id', $timeSlot->id)
                        ->whereDate('start_date', '<=', $bookingDate)
                        ->whereDate('end_date', '>=', $bookingDate)
                        ->value('capacity_override');
                }
                $maxPax = $capacityOverride !== null ? (int) $capacityOverride : ($service->capacity ?? 0);

                $start_time = $timeSlot?->start_time ? Carbon::parse($timeSlot->start_time) : null;

                if ($start_time && $service?->duration) {
                    list($hours, $minutes, $seconds) = explode(':', $service->duration);
                    $end_time = $start_time->copy()->addHours($hours)->addMinutes($minutes)->addSeconds($seconds);
                } else {
                    $end_time = null;
                }

                $leadCustomer = $booking_item->customers->firstWhere('pivot.is_lead', 1);
                if (!$leadCustomer && $booking_item->booking?->customer_id) {
                    $leadCustomer = Customer::find($booking_item->booking->customer_id);
                }
                $leadName = $leadCustomer?->full_name ?? $booking_item->booking->lead_name ?? '';
                $leadEmail = $leadCustomer?->email_address ?? '';
                $leadPhone = $leadCustomer?->contact_number ?? '';
                $leadRow = [
                    'customer_id' => $leadCustomer?->id,
                    'full_name' => $leadName,
                    'email_address' => $leadEmail,
                    'contact_number' => $leadPhone,
                    'type' => 'adult',
                    'is_lead' => true,
                    'is_indemnity' => false,
                    'files' => $booking_item->booking?->files,
                ];

                $customersList = [$leadRow];
                $indemnityManifest = $booking_item->customer_manifests
                    ?->firstWhere('is_indemnity', 1);
                if ($indemnityManifest?->customer_id) {
                    $indemnityCustomer = $booking_item->customers
                        ->firstWhere('id', $indemnityManifest->customer_id);
                    if ($indemnityCustomer) {
                        if ($leadCustomer?->id && $leadCustomer->id === $indemnityCustomer->id) {
                            $customersList[0]['is_indemnity'] = true;
                        } else {
                            $customersList[] = [
                                'customer_id' => $indemnityCustomer->id,
                                'full_name' => $indemnityCustomer->full_name,
                                'email_address' => $indemnityCustomer->email_address,
                                'contact_number' => $indemnityCustomer->contact_number,
                                'type' => 'adult',
                                'is_lead' => false,
                                'is_indemnity' => true,
                                'files' => $booking_item->booking?->files,
                            ];
                        }
                    }
                }

                $bookingNotes = BookingNote::with('creator:id,name')
                    ->where('booking_id', $booking_item->booking_id)
                    ->where('booking_item_id', $booking_item->id)
                    ->where('type', 'booking_note')
                    ->orderByDesc('created_at')
                    ->get()
                    ->map(function ($note) {
                        return [
                            'id' => $note->id,
                            'note' => $note->note,
                            'created_at' => $note->created_at?->format('Y-m-d H:i:s'),
                            'created_by' => $note->creator?->name,
                        ];
                    });
                $latestBookingNote = $bookingNotes->first()['note'] ?? null;

                $info = [
                    'id' => $booking_item->booking->id,
                    'booking_item_id' => $booking_item->id,
                    'linked_activity_count' => $linkedActivitiesByBookingId->get($booking_item->booking_id, collect())->count(),
                    'linked_activities' => $linkedActivitiesByBookingId->get($booking_item->booking_id, collect())->all(),
                    'reference' => $booking_item->booking->reference,
                    'lead_name' => $leadName,
                    'lead_email' => $leadEmail,
                    'lead_phone' => $leadPhone,
                    'lead_id' => $leadCustomer?->id ?? $booking_item->booking->customer_id,
                    'bookingPax' => $booking_item->booking_inventory?->pax ?? 0, // $booking->customers->count(),
                    'maxPax' => $maxPax, // date override capacity when present, otherwise service capacity
                    'service' => $booking_item->service?->name ?? '',
                    'time_start' => $start_time?->format('H:i:s'),
                    'time_end' => $end_time?->format('H:i:s'),
                    'price' => round($price ?? 0, 2),
                    'paid' =>  round($paid ?? 0, 2),
                    'due' =>  round($due ?? 0, 2),
                    'rate_breakdown' => $this->buildRateBreakdown($booking_item),
                    'customers' => $customersList,
                    'dueStatus' => $due > 0 ? true : false,
                    'due_date' => $booking_item->booking->due_date,
                    'booking_date' => $booking_item->booking_inventory?->date,
                    'inventory_time_slot_id' => $booking_item->booking_inventory?->inventory_time_slot_id,
                    'service_id' => $booking_item->service_id,
                    'season_id' => $booking_item->season_id,
                    'booking_note' => $latestBookingNote,
                    'booking_notes' => $bookingNotes,
                    'is_cancelled' => $booking_item->trashed() || ($booking_item->booking && $booking_item->booking->trashed()),
                    'is_payment_expired' => $booking_item->booking?->payment_window_expired_at !== null
                        && (int) $booking_item->booking?->status_payment_id !== 2,
                    'payment_window' => $booking_item->trashed() ? null : ($paymentWindows[$booking_item->booking_id] ?? null),
                    'payment_window_expired_at' => $booking_item->booking?->payment_window_expired_at?->format('Y-m-d H:i:s'),
                ];
                return $info;
            } catch (\Throwable $e) {
                Log::error('Booking', [
                    'message' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                    'input' => $booking_item,
                ]);
                return null;
            }
        })->filter()->values();

        $lookups = LookupItem::defaultsForTeam($teamId);
        $today = now()->toDateString();
        $activities = Service::whereIn('id', $visibleServiceIds)
            ->whereHas('seasons', function ($query) use ($today) {
            $query->whereDate('end_date', '>=', $today);
        })
            ->with(['seasons' => function ($query) use ($today) {
                $query->whereDate('end_date', '>=', $today);
            }])
            ->orderBy('name')
            ->get();
        //dd($formatted);

        $closeouts = Closeout::with('closeout_day_time_slots')
            ->whereIn('service_id', $visibleServiceIds)
            ->get(['id', 'service_id', 'season_id', 'start_date', 'end_date']);

        return Inertia::render('Admin/Bookings/Index', [
            'bookingFilterDiagnosticsEnabled' => (bool) config('diagnostics.booking_filter_logging_enabled'),
            'bookingFilterIncludesInactive' => $includeInactive,
            'bookingBoardVersion' => $boardVersion,
            'bookingsRefreshedAt' => now('Africa/Johannesburg')->format('j M Y, H:i'),
            'bookings' => $formatted,
            'lookups' => $lookups,
            'services' => $services,
            'activities' => $activities,
            'closeouts' => $closeouts,
            // 'promotions' => $promotions
        ]);
    }

    public function boardVersion()
    {
        abort_if(Gate::denies('bookings_access'), Response::HTTP_FORBIDDEN);
        $teamId = auth()->user()->team_id;
        abort_unless($teamId, Response::HTTP_FORBIDDEN);

        return response()->json(['version' => BookingBoardVersion::current((int) $teamId)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function logFilterDiagnostics(Request $request)
    {
        abort_if(Gate::denies('bookings_access'), 403);
        if (! config('diagnostics.booking_filter_logging_enabled')) {
            return response()->noContent();
        }

        $filters = $request->validate([
            'view_mode' => ['required', 'in:day,week,range'],
            'selected_date' => ['nullable', 'date_format:Y-m-d'],
            'range_start' => ['nullable', 'date_format:Y-m-d'],
            'range_end' => ['nullable', 'date_format:Y-m-d'],
            'service_id' => ['required', 'integer', 'min:0'],
            'cleared_service_id' => ['nullable', 'integer', 'min:1'],
            'search_active' => ['required', 'boolean'],
            'include_inactive' => ['required', 'boolean'],
            'server_includes_inactive' => ['required', 'boolean'],
            'show_empty_slots' => ['required', 'boolean'],
            'received_rows' => ['required', 'integer', 'min:0'],
            'before_service_filter' => ['required', 'integer', 'min:0'],
            'after_service_filter' => ['required', 'integer', 'min:0'],
            'matching_rows' => ['required', 'integer', 'min:0'],
        ]);

        Log::info('Admin bookings filter diagnostic', [
            'user_id' => $request->user()->id,
            'team_id' => $request->user()->team_id,
            ...$filters,
        ]);

        return response()->noContent();
    }

    public function create(Request $request)
    {

        $users = User::select('name', 'id')->get();
        $today = now()->toDateString();
        $status_bookings = TypeBooking::select('name', 'id')->get();
        $wholesalers = Wholesaler::select('id', 'name')->where('team_id', auth()->user()->team_id)->get();
        //$services = Service::select('id', 'name')->get();
        $services = Service::select('id', 'name', 'allow_internal_capacity_override', 'duration', 'capacity')
            ->whereHas('seasons', function ($query) use ($today) {
                $query->whereDate('end_date', '>=', $today);
            })
            ->with([
                'seasons' => function ($query) use ($today) {
                    $query->select('id', 'name', 'start_date', 'end_date', 'service_id', 'rake_rate_adult', 'rake_rate_child', 'rake_rate_guide', 'allow_internal_price_override', 'internal_only', 'status')
                        ->whereDate('end_date', '>=', $today);
                },
                'seasons.inventory',
                'seasons.inventory.inventory_time_slots',
                'seasons.inventory.inventory_slot_ranges',
            ])
            ->get();
        //$seasons = Season::select('id', 'name', 'service_id')->get();
        $seasons = Season::select('start_date', 'id')->get();
        // $inventories = Inventory::select('start_date', 'id')->get();
        $type_affiliates = TypeReferral::select('name', 'id')->get();
        $updated_bies = User::select('name', 'id')->get();
        $customers = Customer::select('full_name as name', 'id')->get();

        $viewMode = $request->input('view_mode', 'week');
        $startDate = Carbon::parse($request->input('start_date', now()));
        $timeslots = Booking::TIME_SLOTS;

        $schedule = [];
        $days = match ($viewMode) {
            'day' => 1,
            'week' => 7,
            'month' => 30,
            default => 7
        };
        $endDate = (clone $startDate)->addDays($days - 1);

        $vouchers = Voucher::select('id', 'voucher_code as name', 'amount', 'note', 'expire_date', 'season_id', 'service_id')->with('season', 'service')->get();
        $discounts = Discount::select('id', 'name', 'applies_to', 'percent_off')->with('services')->get();
        //dd($discounts);
        $wholesaler_rates = WholesalerRate::select('id', 'name', 'wholesaler_id', 'service_id', 'season_id', 'price_adult', 'price_child', 'price_guide', 'bill_back', 'is_prepaid_voucher', 'effective_from', 'effective_to', 'is_active', 'note')
            ->where('team_id', auth()->user()->team_id)
            ->whereHas('wholesaler')
            ->with([
                'service',
                'season',
                'wholesaler' => fn ($query) => $query->withTrashed()->select('id', 'name', 'team_id', 'deleted_at'),
            ])
            ->get();
        $promos = Promotion::select('id', 'name', 'promo_code', 'type', 'value', 'params', 'service_id', 'booking_start_date', 'booking_end_date', 'activity_start_date', 'activity_end_date')
            ->with('service')
            ->get();
        $lookups = LookupItem::defaultsForTeam(auth()->user()->team_id);
        $teamId = (int) auth()->user()->team_id;
        $settings = LookupItem::settingsForTeam($teamId);
        $countries = Country::select('id', 'name', 'phonecode')
            ->whereNotNull('phonecode')
            ->orderBy('name')
            ->get();
        $this->logPromoDiscountVisibility(
            $request->input('service_id') ? (int) $request->input('service_id') : null,
            'booking_create'
        );
        return Inertia::render('Admin/Bookings/Create', [
            'wholesalers' => $wholesalers,
            'services' => $services,
            'inventories' => $seasons,
            'type_affiliates' => $type_affiliates,
            'updated_bies' => $updated_bies,
            'users' => $users,
            'status_bookings' => $status_bookings,
            'schedule' => $schedule,
            'start_date' => $startDate->toDateString(),
            'view_mode' => $viewMode,
            'days' => collect(CarbonPeriod::create($startDate, $endDate))
                ->map(fn(\Carbon\Carbon $d) => $d->format('D d'))
                ->values(),
            'adults' => 0,
            'children' => 0,
            'guides' => 0,
            'availableTimes' => [],
            'vouchers' => $vouchers,
            'discounts' => $discounts,
            'wholesaler_rates' => $wholesaler_rates,
            'promos' => $promos,
            'lookups' => $lookups,
            'settings' => $settings,
            'countries' => $countries,
        ]);
    }

    public function store(StoreBookingRequest $request)
    {
        //dd($request->all());

        $validated = $request->validate([
            'booking_id' => 'integer', //   "lead_person" => "Lead Person"
            'lead_person' => 'required|string', //   "lead_person" => "Lead Person"
            'lead_email' => 'required|email', //   "lead_email" => "Lead Email"
            'lead_mobile' => 'required|string', //   "lead_mobile" => "Lead Mobile"
            'nationality_id' => 'nullable|exists:countries,id',
            'referral_source' => 'nullable|exists:type_referrals,id',
            'activity_items' => 'nullable|array',
            'selected_slot' => 'required_without:activity_items|array', //   "selected_slot" => array:3 [â–¶] date "2025-07-28" "selected_slot" => array:3 [â–¶] time "08:00:00"

            'service_id' => 'required_without:activity_items|nullable|integer', //   "season_id" => "2"
            'season_id' => 'required_without:activity_items|nullable|integer', //   "season_id" => "2"
            'corporate_customer' => 'nullable|boolean', // Hidden legacy field; keep nullable for old payloads.
            'send_sms' => 'nullable|boolean', // Hidden legacy field; keep nullable for old payloads.
            'booking_date' => 'required_without:activity_items|nullable|date', //   "booking_date" => "2025-07-28"
            'start_time' => 'required_without:activity_items|nullable', //   "start_time" => "08:00:00"

            'add_consultant' => 'boolean', //   "add_consultant" => "true"
            'consultant_name' => 'string|nullable', //   "consultant_name" => "Consultant Name"
            'consultant_email' => 'email|nullable', //   "consultant_email" => "Consultant Email"
            'consultant_mobile' => 'string|nullable', //   "consultant_mobile" => "Consultant Email Consultant Mobile"
            'needs_pickup' => 'boolean', //   "needs_pickup" => "true"
            'web_booking' => 'boolean', //   "web_booking" => "true"
            'include_media' => 'boolean', //   "videos_photos" => "true"
            'override_timeslots' => 'boolean', //   "override_timeslots" => "true"
            'override_capacity' => 'boolean',
            'override_rates' => 'boolean',
            'exclusive_resource' => 'boolean', //   "exclusive_resource" => "true"

            'invoice_note' => 'string|nullable', //   "invoice_note" => "Add Invoice Note"
            'email_reminder' => 'string|nullable', //   "email_reminder" => "Add Email Reminder"
            'booking_note' => 'string|nullable', //   "booking_note" => "Add Booking Note"

            'adults' => 'required_without:activity_items|nullable|integer|min:0', //   "adults" => "1"
            'children' => 'nullable|integer|min:0', //   "children" => "2"      
            'guides' => 'nullable|integer|min:0', //   "guides" => "2"
            'adult' => 'numeric|nullable',
            'child' => 'numeric|nullable',
            'guide' => 'numeric|nullable',
            'rate_per_adult' => 'numeric|nullable',
            'rate_per_child' => 'numeric|nullable',
            'rate_per_guide' => 'numeric|nullable',
            'booking_total' => 'required_without:activity_items|nullable|numeric',
            'meal_extra_enabled' => 'nullable|boolean',
            'meal_extra_quantity' => 'nullable|numeric|min:0',
            'meal_extra_unit_price' => 'nullable|numeric|min:0',
            ...$this->bookingExtraValidationRules(),
            'override_reason' => 'required_if:override_rates,1|nullable|string',

            'is_wholesaler' => 'boolean', //   "is_wholesaler" => "true"
            'wholesaler_id' => 'integer|nullable', //   "wholesaler_id" => "1"
            'wholesaler_rate_id' => 'integer|nullable|exists:wholesaler_rates,id',
            'discount_lines' => 'array|nullable',
            'invoice_discount_id' => 'nullable|exists:discounts,id',
            'promoCode' => 'nullable|string',
            'redeem_voucher' => 'string|nullable', //   "redeem_voucher" => "Voucher Code"
            'pay_later' => 'boolean', //   "pay_later" => "true"
            'send_invoice' => 'boolean',
            'send_quote' => 'boolean',
        ], $this->bookingExtraValidationMessages());
        $teamId = (int) auth()->user()->team_id;
        $settings = LookupItem::settingsForTeam($teamId);
        $pickupEnabled = $settings['enable_pickup_dropoff'] ?? true;
        $autoSendInvoiceSetting = $settings['auto_send_invoice_on_booking'] ?? false;
        $autoSendQuoteSetting = $settings['auto_send_quote_on_booking'] ?? false;
        $autoSendInvoice = $this->shouldSendBookingDocument($teamId, $autoSendInvoiceSetting, (bool) ($validated['send_invoice'] ?? false));
        $autoSendQuote = $this->shouldSendBookingDocument($teamId, $autoSendQuoteSetting, (bool) ($validated['send_quote'] ?? false));
        $validated['needs_pickup'] = $pickupEnabled ? ($validated['needs_pickup'] ?? false) : false;
        try {
            $activityItems = $this->normaliseActivityItems($request->input('activity_items', []));
            if (count($activityItems) > 1) {
                $booking = $this->storeMultiActivityBooking($validated, $activityItems, $autoSendInvoice, $autoSendQuote);
                Log::info('multi-activity booking created', [
                    'booking' => $booking,
                    'activity_count' => count($activityItems),
                ]);
                $message = "Booking {$booking->reference} saved successfully.";
                if ($validated['pay_later'] || ((float) ($booking->tot_paid ?? 0) >= (float) ($booking->grand_tot_due ?? 0) && $this->bookingExtrasTotal($booking) <= 0)) {
                    return redirect()
                        ->route('admin.bookings.index')
                        ->with('success', $message);
                }

                return redirect()
                    ->route('admin.booking-payments.create', $booking->id)
                    ->with('success', $message);
            }

            $booking = DB::transaction(function () use ($validated, $autoSendInvoice, $autoSendQuote) {
                $renderService = app(RendererService::class);
                $season_id = $validated['season_id'];
                $selected_slot = $validated['selected_slot'];
                //dd($selected_slot['date']);
                $season = Season::findOrFail($season_id);
                $service = Service::findOrFail($season->service_id);
                $overrideCapacity = !empty($validated['override_capacity']);
                if ($overrideCapacity && !(bool) $service->allow_internal_capacity_override) {
                    throw ValidationException::withMessages([
                        'override_capacity' => 'Override capacity is not allowed for this service.',
                    ]);
                }
                $overrideRates = !empty($validated['override_rates']);
                if ($overrideRates && !(bool) $season->allow_internal_price_override) {
                    throw ValidationException::withMessages([
                        'override_rates' => 'Override rates are not allowed for this season.',
                    ]);
                }
                if ($overrideRates) {
                    $validated['promoCode'] = null;
                    $validated['discount_lines'] = [];
                    $validated['wholesaler_id'] = null;
                    $validated['wholesaler_rate_id'] = null;
                    $validated['is_wholesaler'] = false;
                }
                if (!empty($validated['invoice_discount_id'])) {
                    $validated['promoCode'] = null;
                    $validated['discount_lines'] = [];
                    $validated['wholesaler_id'] = null;
                    $validated['wholesaler_rate_id'] = null;
                    $validated['is_wholesaler'] = false;
                }
                $inventory = Inventory::where('season_id', $season->id)->first();

                // if (($validated['wholesaler_id'] && $validated['promoCode']) || (!$validated['wholesaler_id'] && $validated['discount_lines']) || ($validated['promoCode'] && $validated['discount_lines'])) {
                //     abort(404, 'Tonly one type of discount is permitted.');
                // }

                if (!$inventory) {
                    abort(404, 'This season has no inventory.');
                }
                $inventoryTypeDayId = $this->resolveInventoryTypeDayId($inventory, $selected_slot['activityDate'] ?? $validated['booking_date']);
                $overrideTimeSlots = !empty($validated['override_timeslots']);
                if ($overrideTimeSlots && !(bool) $inventory->allow_internal_override) {
                    throw ValidationException::withMessages([
                        'override_timeslots' => 'Override time slots are not allowed for this inventory.',
                    ]);
                }
                $inventoryTimeSlot = $inventory->resolveCreateBookingSlot(
                    $validated['booking_date'],
                    $selected_slot['time'] ?? '',
                    ctype_digit((string) $validated['start_time']) ? (int) $validated['start_time'] : null,
                );
                //$inventoryTypeDay = InventoryTypeDay::where('inventory_id', $inventory->id)->first();

                if (!$inventoryTimeSlot) {
                    throw ValidationException::withMessages([
                        'start_time' => 'Selected time slot does not exist. Use Override Time Slots to add it.',
                    ]);
                }
                $adultsCount = (int) ($validated['adults'] ?? 0);
                $childrenCount = (int) ($validated['children'] ?? 0);
                $guidesCount = (int) ($validated['guides'] ?? 0);
                $this->assertWholesalerRateExists(
                    $validated['is_wholesaler'] ? ($validated['wholesaler_id'] ?? null) : null,
                    (int) $validated['season_id'],
                    (int) $validated['service_id'],
                    $validated['booking_date'],
                    $validated['is_wholesaler'] ? ($validated['wholesaler_rate_id'] ?? null) : null
                );
                $pricing = app(PricingService::class)->calculate([
                    'service_id' => $validated['service_id'],
                    'team_id' => auth()->user()->team_id,
                    'season_id' => $validated['season_id'],
                    'booking_date' => $validated['booking_date'],
                    'wholesaler_id' => $validated['is_wholesaler'] ? ($validated['wholesaler_id'] ?? null) : null,
                    'wholesaler_rate_id' => $validated['is_wholesaler'] ? ($validated['wholesaler_rate_id'] ?? null) : null,
                    'promo_code' => $validated['promoCode'] ?? null,
                    'invoice_discount_id' => $validated['invoice_discount_id'] ?? null,
                    'adults' => $adultsCount,
                    'children' => $childrenCount,
                    'guides' => $guidesCount,
                    'discount_lines' => $validated['discount_lines'] ?? [],
                    'override_rates' => $overrideRates,
                    'override_rate_adult' => $validated['rate_per_adult'] ?? null,
                    'override_rate_child' => $validated['rate_per_child'] ?? null,
                    'override_rate_guide' => $validated['rate_per_guide'] ?? null,
                ]);
                if (!empty($validated['promoCode']) && empty($pricing['applied_promotion'])) {
                    throw ValidationException::withMessages([
                        'promoCode' => 'The selected promo is not valid for this service/date. Please choose another promo or recalculate from rack.',
                    ]);
                }
                $this->assertPricingMatches((float) $validated['booking_total'], (float) $pricing['total_price']);
                $rateAdult = round((float) ($pricing['applied_rates']['adult'] ?? 0), 2);
                $rateChild = round((float) ($pricing['applied_rates']['child'] ?? 0), 2);
                $rateGuide = round((float) ($pricing['applied_rates']['guide'] ?? 0), 2);
                $amount_adults = round((float) ($pricing['totals_by_type']['adult'] ?? 0), 2);
                $amount_children = round((float) ($pricing['totals_by_type']['child'] ?? 0), 2);
                $amount_guides = round((float) ($pricing['totals_by_type']['guide'] ?? 0), 2);
                $discountLines = $pricing['discount_lines'] ?? [];
                $prepaidWholesalerVoucher = $this->isPrepaidWholesalerVoucher($pricing);
                $appliedWholesalerRateId = $this->appliedWholesalerRateId($pricing);
                $invoiceDiscountId = (int) ($validated['invoice_discount_id'] ?? 0);
                if ($invoiceDiscountId && empty($discountLines)) {
                    // Persist invoice-level discounts as per-type discount lines so booking_discount_items can represent them.
                    $discountLines = collect($pricing['line_items'] ?? [])
                        ->filter(fn($line) => in_array($line['type'] ?? null, ['adult', 'child', 'guide'], true) && (int) ($line['count'] ?? 0) > 0)
                        ->map(fn($line) => [
                            'type' => $line['type'],
                            'count' => (int) ($line['count'] ?? 0),
                            'discount_id' => $invoiceDiscountId,
                            'base_rate' => (float) ($line['base_rate'] ?? 0),
                            'final_rate' => (float) ($line['final_rate'] ?? 0),
                        ])
                        ->values()
                        ->all();
                }
                $requestedPax = $adultsCount + $childrenCount;
                $canOverrideCapacity = !empty($validated['override_capacity']) && (bool) $service->allow_internal_capacity_override;
                if (!$canOverrideCapacity) {
                    $this->validateSlotCapacity(
                        $service,
                        $validated['booking_date'],
                        $inventoryTimeSlot->id,
                        $requestedPax,
                        auth()->user()->team_id,
                        includeSameTimeSlots: true,
                    );
                }
                // TODO figure out why we changed to only amount below that seems like a bad idea
                $amount = round((float) ($pricing['total_price'] ?? 0), 2);
                // $amount = (int) ($validated['adult'] ?? 0) + (int) ($validated['child'] ?? 0) + (int) ($validated['guide'] ?? 0);
                // TODO: if we ever move to multiple bookings per customer, we need to add the booking fee to the amount
                $booking = null; // Booking::where('id', $validated['booking_id'])->where('status_payment_id', 1)->first();
                if (!$booking) {
                    // 1. Create or find customer
                    $customer = Customer::create([
                        'email_address' => $validated['lead_email'],
                        'full_name' => $validated['lead_person'],
                        'contact_number' => $validated['lead_mobile'],
                        'nationality_id' => $validated['nationality_id'] ?? null,
                    ]);
                    $vatLookup = LookupItem::findDefaultForTeam('vat_rate', auth()->user()->team_id);
                    $vatMultiplier = $vatLookup?->multiplier ?? 1.15;
                    // 2. Create booking
                    $booking = Booking::create([
                        'user_id' => auth()->user()->id,
                        'session_id' => null,
                        'lead_name' => $customer->full_name,
                        'type_booking_id' => 1,
                        'status_payment_id' => 1,
                        'is_sms' => (bool) ($validated['send_sms'] ?? false),
                        'is_corporate' => (bool) ($validated['corporate_customer'] ?? false),
                        'due_date' => $validated['booking_date'],
                        'tot_paid' => 0,
                        'grand_tot_due' => $amount,
                        'reference' => 'REF-' . strtoupper(Str::random(6)), //Str::uuid(),
                        'customer_id' => $customer->id,
                        'team_id' => auth()->user()->team_id,
                    ]);
                } else {
                    $booking->update([
                        'grand_tot_due' => $booking->grand_tot_due + $amount,
                        'updated_at' => now(),
                    ]);
                }

                $booking_price  = null;
                if (!empty($discountLines)) {
                    $booking_discount = BookingDiscount::create([
                        'booking_id'     => $booking->id,
                        'final_price_adult'    => $rateAdult,
                        'final_price_child'    => $rateChild,
                        'final_price_guide'    => $rateGuide,
                    ]);
                    // Remove old discount lines if you want "sync" behavior
                    $booking_discount->booking_discount_items()->delete();
                    foreach ($discountLines as $line) {
                        $booking_discount->booking_discount_items()->updateOrCreate(
                            [
                                'pax_type'    => $line['type'],
                                'discount_id' => $line['discount_id'],
                            ],
                            [
                                'count'       => $line['count'],
                                'base_rate'   => $line['base_rate'],
                                'final_rate'  => $line['final_rate'],
                            ]
                        );
                    }
                }

                $promotion = Promotion::where('promo_code', $validated['promoCode'])->first();

                $booking_item = BookingItem::create([
                    'booking_id'     => $booking->id,
                    'service_id'     => $season->service_id,
                    'season_id'      => $season->id,
                    'inventory_id'   => $inventory->id,
                    'pax_adults'     => (int) ($validated['adults'] ?? 0),
                    'pax_children'   => (int) ($validated['children'] ?? 0),
                    'pax_guides'     => (int) ($validated['guides'] ?? 0),
                    'price_adult'    => $rateAdult,
                    'price_child'    => $rateChild,
                    'price_guide'    => $rateGuide,
                    'promotion_id'   => $promotion ? $promotion->id : null,
                    'wholesaler_id'  => $validated['wholesaler_id'],
                    'wholesaler_rate_id' => $appliedWholesalerRateId,
                    'discount_id'    => $booking_price ? $booking_price->id : null,
                    'team_id' => auth()->user()->team_id,
                ]);

                // Prepare pivot data
                $pivotData = [];

                $pivotData[$customer->id] = [
                    'team_id' => auth()->user()->team_id,   // TODO: get team from the page or session
                    'is_lead' => 1,     // First customer is lead, rest are not
                ];

                // Sync with pivot data
                $booking_item->customers()->sync($pivotData);

                $bookingDetail = BookingDetail::create([
                    'booking_item_id'     => $booking_item->id,
                    'is_wholesaler_booking' => $validated['is_wholesaler'],
                    'is_needs_pickup' => $validated['needs_pickup'],
                    'is_web_booking' => $validated['web_booking'],
                    'is_videos_photos' => $validated['include_media'],
                    'is_exclusive_resource_use' => $validated['exclusive_resource'],
                    'is_override_capacity' => $validated['override_capacity'] ?? false,
                    'is_override_time_slots' => $validated['override_timeslots'],
                    'referral_source_id' => $validated['referral_source'] ?? null,
                    'team_id'        => auth()->user()->team_id,
                ]);

                if ($validated['is_wholesaler']) {
                    WholesalerBooking::create([
                        'booking_id'     => $booking->id,
                        'wholesaler_id'     => $validated['wholesaler_id'],
                        'consultant_name' => $validated['consultant_name'] ?? '',
                        'consultant_email' => $validated['consultant_email'] ?? '',
                        'consultant_mobile' => $validated['consultant_mobile'] ?? '',
                        'team_id'        => auth()->user()->team_id,
                    ]);
                }
                $inventoryOverride = null;
                if ($overrideRates) {
                    $overrideTime = $inventoryTimeSlot?->start_time ?? ($selected_slot['time'] ?? '00:00:00');
                    $inventoryOverride = InventoryOverride::create([
                        'service_id' => $season->service_id,
                        'season_id' => $season->id,
                        'inventory_id' => $inventory->id,
                        'date' => $validated['booking_date'],
                        'time' => $overrideTime,
                        'capacity_override' => (int) ($service->capacity ?? 0),
                        'price_adult' => (float) ($validated['rate_per_adult'] ?? 0),
                        'price_child' => (float) ($validated['rate_per_child'] ?? 0),
                        'price_guide' => (float) ($validated['rate_per_guide'] ?? 0),
                        'note' => $validated['override_reason'] ?? '',
                        'created_by_id' => auth()->id(),
                        'updated_by_id' => auth()->id(),
                        'team_id' => auth()->user()->team_id,
                    ]);
                }

                // TODO add modal to capture and update inventory overrides then remove the commented code below
                $bookingInventory = BookingInventory::create([
                    'booking_item_id'     => $booking_item->id,
                    'booking_detail_id' => $bookingDetail->id,
                    'adults'     => (int) ($validated['adults'] ?? 0),
                    'children'   => (int) ($validated['children'] ?? 0),
                    'guides'     => (int) ($validated['guides'] ?? 0),
                    'pax'            => (int) ($validated['adults'] ?? 0) + (int) ($validated['children'] ?? 0),
                    'date'           => $validated['booking_date'],
                    'inventory_type_day_id' => $inventoryTypeDayId,
                    'inventory_time_slot_id' => $inventoryTimeSlot->id,
                    'inventory_override_id' => $overrideRates ? $inventoryOverride?->id : null,
                    'team_id'        => auth()->user()->team_id,
                ]);
                // TODO add logic for creating and validating a voucher code
                $bookingFee = BookingFee::create([
                    'booking_item_id'     => $booking_item->id,
                    'booking_detail_id' => $bookingDetail->id,
                    'tot_adults'     => $amount_adults,
                    'tot_children'   => $amount_children,
                    'tot_guides'     => $amount_guides,
                    'is_voucher'     => $validated['redeem_voucher'] ? 1 : 0,
                    'voucher_code'   => $validated['redeem_voucher'] ?? '',
                    'is_prepaid_wholesaler_voucher' => $prepaidWholesalerVoucher,
                    'tot_amount'     => $amount,
                    'tot_paid'       => $prepaidWholesalerVoucher ? $amount : 0,
                    'team_id'        => auth()->user()->team_id,
                ]);
                $this->refreshBookingPaymentTotals($booking, $amount);
                $extrasTotal = $this->syncBookingExtras(
                    $booking,
                    $booking_item,
                    $validated,
                    (float) ((int) ($validated['adults'] ?? 0) + (int) ($validated['children'] ?? 0) + (int) ($validated['guides'] ?? 0))
                );

                $this->syncBookingPriceLines($booking_item, $pricing, $validated['booking_date'], $inventoryTimeSlot->start_time, [
                    'team_id' => auth()->user()->team_id,
                    'wholesaler_id' => $validated['is_wholesaler'] ? ($validated['wholesaler_id'] ?? null) : null,
                    'invoice_discount_id' => $validated['invoice_discount_id'] ?? null,
                    'promotion_id' => $promotion?->id,
                    'wholesaler_rate_id' => $appliedWholesalerRateId,
                    'is_prepaid_wholesaler_voucher' => $prepaidWholesalerVoucher,
                    'override_rates' => $overrideRates,
                    'override_reason' => $validated['override_reason'] ?? null,
                ]);

                $this->createBookingNotes($booking, $booking_item, $validated);
                $this->logAudit('Booking created', $booking, $booking_item, [
                    'service_id' => $booking_item->service_id,
                    'season_id' => $booking_item->season_id,
                    'amount' => $amount,
                    'override_rates' => $overrideRates,
                    'override_reason' => $validated['override_reason'] ?? null,
                ]);

                $invoiceTypeId = $this->getTypeInvoiceId(TypeInvoice::SLUG_STD);
                // TODO: re-enable template-driven invoices when clients are ready.
                $template = InvoiceTemplate::where('is_default', true)
                    ->where('type_invoice_id', $invoiceTypeId)
                    ->where('team_id', auth()->user()->team_id)
                    ->first();
                $invoiceTotal = round($amount + $extrasTotal, 2);
                $amountExVat = round(($invoiceTotal / 1.15), 2);
                $vatAmount = round(($invoiceTotal - $amountExVat), 2);
                $invoice = Invoice::create([
                    'booking_id'     => $booking->id,
                    'gift_voucher_id'    => null,
                    'invoice_date'   => $validated['booking_date'],
                    'due_date'       => $validated['booking_date'],
                    'subtotal'       => $amountExVat,
                    'vat'            => $vatAmount,
                    'total'          => $invoiceTotal,
                    'status'         => 'draft',
                    'invoice_template_id'    => $template?->id,
                    'type_invoice_id' => $invoiceTypeId,
                    'team_id'        => auth()->user()->team_id,

                ]);

                $invoiceItems = InvoiceItem::create([
                    'invoice_id'     => $invoice->id,
                    'pax_adults'     => (int) ($validated['adults'] ?? 0),
                    'pax_children'   => (int) ($validated['children'] ?? 0),
                    'pax_guides'     => (int) ($validated['guides'] ?? 0),
                    'price_adult'    => $rateAdult,
                    'price_child'    => $rateChild,
                    'price_guide'    => $rateGuide,
                    'team_id'        => auth()->user()->team_id,
                    'service_id'     => $season->service_id,
                    'season_id'      => $season->id,
                    'booking_inventory_id' => $bookingInventory->id,
                    'promotion_id'   => $promotion ? $promotion->id : null,
                    'wholesaler_id'  => $validated['wholesaler_id'],
                    'discount_id'    => $booking_price ? $booking_price->id : null,
                ]);

                $site = Team::select('full_name', 'reg_no', 'address', 'address_code', 'account_owner', 'account_number', 'account_type', 'bank_name', 'branch_code')
                    ->find(auth()->user()->team_id);
                $items = $booking?->booking_items->first();
                $data = $renderService->invoice($booking, $customer, $invoice);
                $invoicePdf = Pdf::loadView('invoices.invoice', $data);
                // Optional: tweak DOMPDF options
                $invoicePdf->setPaper('A4', 'portrait');


                $invoiceFilename = 'invoices/' . $data['invoice']['number'] . '.pdf';
                Storage::disk('public')->put($invoiceFilename, $invoicePdf->output());
                $documentLabel = $data['document']['label'] ?? 'Invoice';
                $documentLabelLower = strtolower($documentLabel);
                $reminderContent = !empty($validated['email_reminder'])
                    ? "<p><strong>Reminder</strong></p><p>{$validated['email_reminder']}</p>"
                    : '';
                $content = "
                        <p>Hello {$customer->full_name},</p>
                        <p>Your booking has been created. Payment is required to confirm.</p>
                        <p>Thank you for choosing Canopy Tours.</p>
                        <p>Your booking reference is {$booking->reference}.</p>
                        {$reminderContent}
                        <p>Please contact us if you have any questions.</p>";
                // send mail
                // log in emails table
                if ($autoSendInvoice) {
                    Email::create([
                        'sender'         => config('mail.from.address'),
                        'receiver'       => $validated['lead_email'],
                        'subject'        => $documentLabel . ' ' . $data['invoice']['number'],
                        'body'           => strip_tags($content), // or a summary
                        'attachment_path' => $invoiceFilename,
                        'sent'           => true,
                        'sent_at'        => now(),
                        'user_id'        => auth()->user()->id,
                        'auditable_type' => 'App\Models\Booking',
                        'auditable_id'   => $booking->id,
                        'team_id'        => auth()->user()->team_id,
                    ]);
                    $this->logAudit('Email sent (invoice)', $booking, $booking_item, [
                        'subject' => $documentLabel . ' ' . $data['invoice']['number'],
                        'receiver' => $validated['lead_email'],
                        'attachment' => $invoiceFilename,
                    ]);
                }
                File::create([
                    'team_id'      => $invoice->team_id,
                    'table_name'   => 'invoices',
                    'table_row_id' => $invoice->id,
                    'file_name'    => $data['invoice']['number'] . '.pdf',
                    'file_type'    => "application/pdf",
                    'type_file_id' => 4, // invoice
                    'path'         => $invoiceFilename,
                    'booking_id'   => $booking->id,
                ]);
                if ($autoSendQuote) {
                    $quoteTypeId = $this->getTypeInvoiceId(TypeInvoice::SLUG_QUOTE);
                    // TODO: re-enable template-driven quotes when clients are ready.
                    $quoteTemplate = InvoiceTemplate::where('is_default', true)
                        ->where('type_invoice_id', $quoteTypeId)
                        ->where('team_id', auth()->user()->team_id)
                        ->first();
                    $quoteInvoice = Invoice::create([
                        'booking_id'     => $booking->id,
                        'gift_voucher_id'    => null,
                        'invoice_date'   => $validated['booking_date'],
                        'due_date'       => $validated['booking_date'],
                        'subtotal'       => $amountExVat,
                        'vat'            => $vatAmount,
                        'total'          => $invoiceTotal,
                        'status'         => 'draft',
                        'invoice_template_id'    => $quoteTemplate?->id,
                        'type_invoice_id' => $quoteTypeId,
                        'team_id'        => auth()->user()->team_id,
                    ]);

                    InvoiceItem::create([
                        'invoice_id'     => $quoteInvoice->id,
                        'pax_adults'     => (int) ($validated['adults'] ?? 0),
                        'pax_children'   => (int) ($validated['children'] ?? 0),
                        'pax_guides'     => (int) ($validated['guides'] ?? 0),
                        'price_adult'    => $rateAdult,
                        'price_child'    => $rateChild,
                        'price_guide'    => $rateGuide,
                        'team_id'        => auth()->user()->team_id,
                        'service_id'     => $season->service_id,
                        'season_id'      => $season->id,
                        'booking_inventory_id' => $bookingInventory->id,
                        'promotion_id'   => $promotion ? $promotion->id : null,
                        'wholesaler_id'  => $validated['wholesaler_id'],
                        'discount_id'    => $booking_price ? $booking_price->id : null,
                    ]);

                    $quoteData = $renderService->invoice($booking, $customer, $quoteInvoice);
                    $quotePdf = Pdf::loadView('invoices.invoice', $quoteData);
                    $quotePdf->setPaper('A4', 'portrait');
                    $quoteFilename = 'quotes/' . $quoteData['invoice']['number'] . '.pdf';
                    Storage::disk('public')->put($quoteFilename, $quotePdf->output());

                    Email::create([
                        'sender'         => config('mail.from.address'),
                        'receiver'       => $validated['lead_email'],
                        'subject'        => ($quoteData['document']['label'] ?? 'Quote') . ' ' . $quoteData['invoice']['number'],
                        'body'           => strip_tags($content),
                        'attachment_path' => $quoteFilename,
                        'sent'           => true,
                        'sent_at'        => now(),
                        'user_id'        => auth()->user()->id,
                        'auditable_type' => 'App\Models\Booking',
                        'auditable_id'   => $booking->id,
                        'team_id'        => auth()->user()->team_id,
                    ]);
                    $this->logAudit('Email sent (quote)', $booking, $booking_item, [
                        'subject' => ($quoteData['document']['label'] ?? 'Quote') . ' ' . $quoteData['invoice']['number'],
                        'receiver' => $validated['lead_email'],
                        'attachment' => $quoteFilename,
                    ]);

                    File::create([
                        'team_id'      => $quoteInvoice->team_id,
                        'table_name'   => 'invoices',
                        'table_row_id' => $quoteInvoice->id,
                        'file_name'    => $quoteData['invoice']['number'] . '.pdf',
                        'file_type'    => "application/pdf",
                        'type_file_id' => 4,
                        'path'         => $quoteFilename,
                        'booking_id'   => $booking->id,
                    ]);

                    Mail::to($customer->email_address)->send(new BookingMail($quoteData, [
                        [
                            'data' => $quotePdf->output(),
                            'name' => strtolower($quoteData['document']['label'] ?? 'quote') . "-{$quoteData['invoice']['number']}.pdf",
                            'mime' => 'application/pdf',
                        ],
                    ]));
                }
                /*
                 * Voucher email disabled: replace with boarding pass attachments for internal booking.
                 * We will revisit voucher fields when boarding pass data mapping is updated.
                 */

                $bookingItem = BookingItem::with(
                    'booking',
                    'booking.team',
                    'booking.team.file_logo',
                    'customers',
                    'booking_inventory.inventory_time_slot',
                    'booking_inventory.inventory_type_day.type_day',
                    'booking_fee'
                )->where('booking_id', $booking->id)->first();

                $passData = $this->getPassDetails($bookingItem);
                $html = view('pdfs.boarding-pass', ['data' => $passData])->render();
                $dir = "pass/{$bookingItem->id}";
                $fileName = "{$dir}/boarding_pass_{$bookingItem->id}.pdf";
                $disk = Storage::disk('public');
                $fullPath = $disk->path($fileName);
                $boardingPassAvailable = $disk->exists($fileName);
                if (!$boardingPassAvailable) {
                    $disk->makeDirectory($dir);
                    $boardingPassAvailable = $this->tryGenerateBoardingPassPdf(
                        $html,
                        $fullPath,
                        $booking,
                        $bookingItem
                    );
                }

                if ($autoSendInvoice && $boardingPassAvailable) {
                    Email::create([
                        'sender'         => config('mail.from.address'),
                        'receiver'       => $customer->email_address,
                        'subject'        => 'Your Boarding Pass - ' . $documentLabel . ' ' . $data['invoice']['number'],
                        'body'           => strip_tags($content),
                        'attachment_path' => $fileName,
                        'sent'           => true,
                        'sent_at'        => now(),
                        'user_id'        => auth()->user()->id,
                        'auditable_type' => BookingItem::class,
                        'auditable_id'   => $bookingItem->id,
                        'team_id'        => $bookingItem->team_id,
                    ]);
                    $this->logAudit('Email sent (boarding pass)', $booking, $bookingItem, [
                        'receiver' => $customer->email_address,
                        'attachment' => $fileName,
                    ]);
                }
                if ($boardingPassAvailable) {
                    File::create([
                        'team_id'      => $bookingItem->team_id,
                        'table_name'   => 'BookingItem',
                        'table_row_id' => $bookingItem->id,
                        'file_name'    =>  $fileName,
                        'file_type'    => "application/pdf",
                        'type_file_id' => 6,
                        'path'         => $fileName,
                        'booking_id'   => $booking->id,
                    ]);
                }
                $attachments = [
                    [
                        'data' => $invoicePdf->output(),
                        'name' => "{$documentLabelLower}-{$data['invoice']['number']}.pdf",
                        'mime' => 'application/pdf',
                    ],
                ];
                if ($boardingPassAvailable) {
                    $attachments[] = [
                        'data' => file_get_contents($fullPath),
                        'name' => $fileName,
                        'mime' => 'application/pdf',
                    ];
                }
                // //send mail
                $messageData = [
                    'invoice' => [
                        'number' => $booking->reference ?? 'INV-No',
                        'date' => now()->format('Y-m-d'),
                    ],
                    'customer' => [
                        'name' => $customer->full_name,
                    ],
                    'booking' => [
                        'reference' => $booking->reference,
                    ],
                ];


                if ($autoSendInvoice) {
                    Mail::to($customer->email_address)->send(new BookingMail($messageData, $attachments));
                }


                // //send mail
                //$sent = Mail::to($validated['lead_email'])->send(new InvoiceMail($data, $pdf));

                // Log::info('invoice email sent', [
                //     'sent' => $sent,
                // ]);


                return $booking;
            });

            // 4. Save to booking_inventories or other linked tables
            // return response()->json([
            //     'success' => true,
            //     'booking_id' => $booking->id,
            //     'redirect_url' => route('front.payment.review', ['booking' => $booking->id]) //  route('payfast.checkout', ['booking' => $booking->id])
            // ]);
            //return redirect()->back()->with('booking_id', $booking->id);
            //return redirect()->route('admin.bookings.index');
            Log::info('booking created', [
                'booking' => $booking,
            ]);
            $message = "Booking {$booking->reference} saved successfully.";
            if ($validated['pay_later'] || ((float) ($booking->tot_paid ?? 0) >= (float) ($booking->grand_tot_due ?? 0) && $this->bookingExtrasTotal($booking) <= 0)) {
                return redirect()
                    ->route('admin.bookings.index')
                    ->with('success', $message);
            }

            return redirect()
                ->route('admin.booking-payments.create', $booking->id)
                ->with('success', $message);
            // return Inertia::location(route('admin.booking_payments.create') . '?booking_id=' . $booking->id);
            // return Inertia::location(route('admin.booking_payments.edit', $booking->id));
            // return redirect()->route('admin.booking_payments.edit', ['booking' => $booking->id]);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors([
                'promoCode' => $e->getMessage(),
            ])->withInput();
        } catch (\Throwable $e) {
            Log::error('Booking failed and rolled back', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'input' => $validated,
            ]);
            return back()->with([
                'error' => 'Something went wrong while saving your booking. Please try again.',
            ])->withInput();
            // return response()->json([
            //     'success' => false,
            //     'error' => 'Something went wrong while saving your booking. Please try again.',
            // ], 500);
        }


        // $booking = Booking::create($request->all());
        // $booking->customers()->sync($request->input('customers', []));

        //return redirect()->route('admin.bookings.index');
    }

    private function resolveInventoryTypeDayId(Inventory $inventory, string $date): int
    {
        $typeDayId = Carbon::parse($date)->dayOfWeekIso;
        $inventoryTypeDayId = InventoryTypeDay::where('inventory_id', $inventory->id)
            ->where('type_day_id', $typeDayId)
            ->value('id');

        if (!$inventoryTypeDayId) {
            throw ValidationException::withMessages([
                'booking_date' => 'Selected booking date is not available for this inventory.',
            ]);
        }

        return (int) $inventoryTypeDayId;
    }

    private function normaliseActivityItems(array $items): array
    {
        return collect($items)
            ->filter(fn($item) => is_array($item))
            ->map(function (array $item) {
                $item['adults'] = (int) ($item['adults'] ?? 0);
                $item['children'] = (int) ($item['children'] ?? 0);
                $item['guides'] = (int) ($item['guides'] ?? 0);
                $item['booking_total'] = round((float) ($item['booking_total'] ?? 0), 2);
                $item['discount_lines'] = is_array($item['discount_lines'] ?? null) ? $item['discount_lines'] : [];
                $item['selected_slot'] = is_array($item['selected_slot'] ?? null) ? $item['selected_slot'] : [];

                return $item;
            })
            ->filter(fn($item) => !empty($item['service_id']) && !empty($item['season_id']) && !empty($item['booking_date']))
            ->values()
            ->all();
    }

    private function syncBookingExtras(Booking $booking, ?BookingItem $bookingItem, array $payload, ?float $defaultQuantity = null): float
    {
        $incomingExtras = $this->normaliseBookingExtras($payload, $defaultQuantity);
        $existingIds = BookingExtra::withTrashed()
            ->where('booking_id', $booking->id)
            ->pluck('id')
            ->map(fn($id) => (int) $id)
            ->all();
        $incomingExtras = array_map(function (array $extra) use ($existingIds) {
            if (!empty($extra['id']) && !in_array((int) $extra['id'], $existingIds, true)) {
                $extra['id'] = null;
            }

            return $extra;
        }, $incomingExtras);
        $incomingIds = collect($incomingExtras)->pluck('id')->filter()->map(fn($id) => (int) $id)->all();

        BookingExtra::where('booking_id', $booking->id)
            ->when(!empty($incomingIds), fn($query) => $query->whereNotIn('id', $incomingIds))
            ->delete();

        if (empty($incomingExtras)) {
            return 0.0;
        }

        $total = 0.0;
        foreach ($incomingExtras as $extra) {
            $data = [
                'booking_id' => $booking->id,
                'booking_item_id' => $bookingItem?->id,
                'service_id' => $bookingItem?->service_id,
                'team_id' => $booking->team_id,
                'type' => BookingExtra::TYPE_CUSTOM,
                'name' => $extra['name'],
                'description' => $extra['description'],
                'quantity' => $extra['quantity'],
                'unit_price' => $extra['unit_price'],
                'total_amount' => $extra['total_amount'],
                'exclude_from_franchise_fees' => true,
                'meta' => [
                    'source' => 'admin_booking',
                    'pricing_note' => 'Excluded from Franchise Fees; collected as payment additional amount.',
                ],
            ];

            if (!empty($extra['id'])) {
                BookingExtra::where('booking_id', $booking->id)
                    ->where('id', $extra['id'])
                    ->update($data);
            } else {
                BookingExtra::create($data);
            }

            $total = round($total + $extra['total_amount'], 2);
        }

        return $total;
    }

    private function normaliseBookingExtras(array $payload, ?float $defaultQuantity = null): array
    {
        $rows = $payload['booking_extras'] ?? [];
        if (empty($rows) && !empty($payload['meal_extra_enabled'])) {
            $rows = [[
                'name' => 'Meal',
                'quantity' => $payload['meal_extra_quantity'] ?? $defaultQuantity ?? 0,
                'unit_price' => $payload['meal_extra_unit_price'] ?? 0,
            ]];
        }

        return collect(is_array($rows) ? $rows : [])
            ->filter(fn($row) => is_array($row))
            ->map(function (array $row) {
                $quantity = round((float) ($row['quantity'] ?? 0), 2);
                $unitPrice = round((float) ($row['unit_price'] ?? 0), 2);
                $total = round($quantity * $unitPrice, 2);
                $name = trim((string) ($row['name'] ?? $row['description'] ?? ''));
                $name = $name !== '' ? $name : 'Extra';
                return [
                    'id' => !empty($row['id']) ? (int) $row['id'] : null,
                    'name' => $name,
                    'description' => trim((string) ($row['description'] ?? '')) ?: null,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'total_amount' => $total,
                ];
            })
            ->filter(fn($row) => $row['quantity'] > 0 && $row['unit_price'] > 0 && $row['total_amount'] > 0)
            ->values()
            ->all();
    }

    private function bookingExtraValidationRules(): array
    {
        return [
            'booking_extras' => 'nullable|array',
            'booking_extras.*' => 'required|array',
            'booking_extras.*.id' => 'nullable|integer|exists:booking_extras,id',
            'booking_extras.*.name' => 'required|string|max:30',
            'booking_extras.*.description' => 'nullable|string|max:255',
            'booking_extras.*.quantity' => 'required|integer|min:1',
            'booking_extras.*.unit_price' => 'required|numeric|min:0.01|decimal:0,2',
        ];
    }

    private function bookingExtraValidationMessages(): array
    {
        return [
            'booking_extras.*.name.required' => 'Enter an item name for this extra.',
            'booking_extras.*.name.max' => 'Use 30 characters or fewer for the extra item.',
            'booking_extras.*.quantity.required' => 'Enter a quantity for this extra.',
            'booking_extras.*.quantity.integer' => 'Extra quantity must be a whole number.',
            'booking_extras.*.quantity.min' => 'Extra quantity must be at least 1.',
            'booking_extras.*.unit_price.required' => 'Enter an amount for this extra.',
            'booking_extras.*.unit_price.min' => 'Extra amount must be greater than zero.',
            'booking_extras.*.unit_price.decimal' => 'Extra amount must have no more than two decimal places.',
        ];
    }

    private function bookingExtrasTotal(Booking $booking): float
    {
        return round((float) BookingExtra::where('booking_id', $booking->id)->sum('total_amount'), 2);
    }

    private function storeMultiActivityBooking(array $validated, array $activityItems, bool $autoSendInvoice, bool $autoSendQuote): Booking
    {
        return DB::transaction(function () use ($validated, $activityItems, $autoSendInvoice, $autoSendQuote) {
            $renderService = app(RendererService::class);
            $teamId = auth()->user()->team_id;

            $customer = Customer::create([
                'email_address' => $validated['lead_email'],
                'full_name' => $validated['lead_person'],
                'contact_number' => $validated['lead_mobile'],
                'nationality_id' => $validated['nationality_id'] ?? null,
            ]);

            $booking = Booking::create([
                'user_id' => auth()->id(),
                'session_id' => null,
                'lead_name' => $customer->full_name,
                'type_booking_id' => 1,
                'status_payment_id' => 1,
                'is_sms' => (bool) ($validated['send_sms'] ?? false),
                'is_corporate' => (bool) ($validated['corporate_customer'] ?? false),
                'due_date' => $activityItems[0]['booking_date'] ?? $validated['booking_date'],
                'tot_paid' => 0,
                'grand_tot_due' => 0,
                'reference' => 'REF-' . strtoupper(Str::random(6)),
                'customer_id' => $customer->id,
                'team_id' => $teamId,
            ]);

            $totalAmount = 0.0;
            $invoiceLines = [];
            $wholesalerIds = [];
            $firstBookingItem = null;

            foreach ($activityItems as $index => $activity) {
                $season = Season::findOrFail($activity['season_id']);
                $service = Service::findOrFail($season->service_id);
                $inventory = Inventory::where('season_id', $season->id)->first();
                if (!$inventory) {
                    throw ValidationException::withMessages([
                        'season_id' => "The {$season->name} season has no inventory.",
                    ]);
                }

                $slotTime = $activity['selected_slot']['time'] ?? $activity['start_time'] ?? null;
                $slotId = $activity['start_time'] ?? '';
                $inventoryTimeSlot = $inventory->resolveCreateBookingSlot(
                    $activity['booking_date'],
                    $slotTime ?? '',
                    ctype_digit((string) $slotId) ? (int) $slotId : null,
                );
                if (!$inventoryTimeSlot) {
                    throw ValidationException::withMessages([
                        'start_time' => 'One of the selected activity time slots does not exist.',
                    ]);
                }

                $overrideRates = !empty($activity['override_rates']);
                if ($overrideRates && !(bool) $season->allow_internal_price_override) {
                    throw ValidationException::withMessages([
                        'override_rates' => 'Override rates are not allowed for one of the selected seasons.',
                    ]);
                }
                if ($overrideRates && trim((string) ($activity['override_reason'] ?? '')) === '') {
                    throw ValidationException::withMessages([
                        "activity_items.{$index}.override_reason" => 'Override reason is required when overriding rates.',
                    ]);
                }

                $isWholesaler = !empty($activity['is_wholesaler']);
                $invoiceDiscountId = (int) ($activity['invoice_discount_id'] ?? 0);
                $promoCode = $activity['promoCode'] ?? null;
                $discountLinesInput = $activity['discount_lines'] ?? [];
                $wholesalerId = $isWholesaler ? ($activity['wholesaler_id'] ?? null) : null;
                $wholesalerRateId = $isWholesaler ? ($activity['wholesaler_rate_id'] ?? null) : null;
                if ($overrideRates || $invoiceDiscountId) {
                    $promoCode = null;
                    $discountLinesInput = [];
                    $wholesalerId = null;
                    $wholesalerRateId = null;
                    $isWholesaler = false;
                }
                $this->assertWholesalerRateExists(
                    $wholesalerId ? (int) $wholesalerId : null,
                    (int) $activity['season_id'],
                    (int) $activity['service_id'],
                    $activity['booking_date'],
                    $wholesalerRateId ? (int) $wholesalerRateId : null
                );

                $pricing = app(PricingService::class)->calculate([
                    'service_id' => $activity['service_id'],
                    'team_id' => $teamId,
                    'season_id' => $activity['season_id'],
                    'booking_date' => $activity['booking_date'],
                    'wholesaler_id' => $wholesalerId,
                    'wholesaler_rate_id' => $wholesalerRateId,
                    'promo_code' => $promoCode,
                    'invoice_discount_id' => $invoiceDiscountId ?: null,
                    'adults' => (int) ($activity['adults'] ?? 0),
                    'children' => (int) ($activity['children'] ?? 0),
                    'guides' => (int) ($activity['guides'] ?? 0),
                    'discount_lines' => $discountLinesInput,
                    'override_rates' => $overrideRates,
                    'override_rate_adult' => $activity['rate_per_adult'] ?? null,
                    'override_rate_child' => $activity['rate_per_child'] ?? null,
                    'override_rate_guide' => $activity['rate_per_guide'] ?? null,
                ]);
                if (!empty($promoCode) && empty($pricing['applied_promotion'])) {
                    throw ValidationException::withMessages([
                        'promoCode' => 'The selected promo is not valid for this service/date. Please choose another promo or recalculate from rack.',
                    ]);
                }
                $this->assertPricingMatches((float) $activity['booking_total'], (float) $pricing['total_price']);

                $rateAdult = round((float) ($pricing['applied_rates']['adult'] ?? 0), 2);
                $rateChild = round((float) ($pricing['applied_rates']['child'] ?? 0), 2);
                $rateGuide = round((float) ($pricing['applied_rates']['guide'] ?? 0), 2);
                $amountAdults = round((float) ($pricing['totals_by_type']['adult'] ?? 0), 2);
                $amountChildren = round((float) ($pricing['totals_by_type']['child'] ?? 0), 2);
                $amountGuides = round((float) ($pricing['totals_by_type']['guide'] ?? 0), 2);
                $amount = round((float) ($pricing['total_price'] ?? 0), 2);
                $prepaidWholesalerVoucher = $this->isPrepaidWholesalerVoucher($pricing);
                $appliedWholesalerRateId = $this->appliedWholesalerRateId($pricing);
                $discountLines = $pricing['discount_lines'] ?? [];
                if ($invoiceDiscountId && empty($discountLines)) {
                    $discountLines = collect($pricing['line_items'] ?? [])
                        ->filter(fn($line) => in_array($line['type'] ?? null, ['adult', 'child', 'guide'], true) && (int) ($line['count'] ?? 0) > 0)
                        ->map(fn($line) => [
                            'type' => $line['type'],
                            'count' => (int) ($line['count'] ?? 0),
                            'discount_id' => $invoiceDiscountId,
                            'base_rate' => (float) ($line['base_rate'] ?? 0),
                            'final_rate' => (float) ($line['final_rate'] ?? 0),
                        ])
                        ->values()
                        ->all();
                }

                $requestedPax = (int) ($activity['adults'] ?? 0) + (int) ($activity['children'] ?? 0);
                $canOverrideCapacity = !empty($activity['override_capacity']) && (bool) $service->allow_internal_capacity_override;
                if (!$canOverrideCapacity) {
                    $this->validateSlotCapacity($service, $activity['booking_date'], $inventoryTimeSlot->id, $requestedPax, $teamId, includeSameTimeSlots: true);
                }

                $promotion = $promoCode ? Promotion::where('promo_code', $promoCode)->first() : null;
                $bookingItem = BookingItem::create([
                    'booking_id' => $booking->id,
                    'service_id' => $season->service_id,
                    'season_id' => $season->id,
                    'inventory_id' => $inventory->id,
                    'pax_adults' => (int) ($activity['adults'] ?? 0),
                    'pax_children' => (int) ($activity['children'] ?? 0),
                    'pax_guides' => (int) ($activity['guides'] ?? 0),
                    'price_adult' => $rateAdult,
                    'price_child' => $rateChild,
                    'price_guide' => $rateGuide,
                    'promotion_id' => $promotion?->id,
                    'wholesaler_id' => $wholesalerId,
                    'wholesaler_rate_id' => $appliedWholesalerRateId,
                    'discount_id' => null,
                    'team_id' => $teamId,
                ]);
                $firstBookingItem ??= $bookingItem;

                $bookingItem->customers()->sync([
                    $customer->id => [
                        'team_id' => $teamId,
                        'is_lead' => 1,
                    ],
                ]);

                $bookingDetail = BookingDetail::create([
                    'booking_item_id' => $bookingItem->id,
                    'is_wholesaler_booking' => $isWholesaler,
                    'is_needs_pickup' => $validated['needs_pickup'],
                    'is_web_booking' => $validated['web_booking'],
                    'is_videos_photos' => $validated['include_media'],
                    'is_exclusive_resource_use' => $validated['exclusive_resource'],
                    'is_override_capacity' => $activity['override_capacity'] ?? false,
                    'is_override_time_slots' => $activity['override_timeslots'] ?? false,
                    'referral_source_id' => $validated['referral_source'] ?? null,
                    'team_id' => $teamId,
                ]);

                if ($isWholesaler && $wholesalerId) {
                    $wholesalerIds[] = $wholesalerId;
                }

                $inventoryOverride = null;
                if ($overrideRates) {
                    $inventoryOverride = InventoryOverride::create([
                        'service_id' => $season->service_id,
                        'season_id' => $season->id,
                        'inventory_id' => $inventory->id,
                        'date' => $activity['booking_date'],
                        'time' => $inventoryTimeSlot->start_time,
                        'capacity_override' => (int) ($service->capacity ?? 0),
                        'price_adult' => (float) ($activity['rate_per_adult'] ?? 0),
                        'price_child' => (float) ($activity['rate_per_child'] ?? 0),
                        'price_guide' => (float) ($activity['rate_per_guide'] ?? 0),
                        'note' => $activity['override_reason'] ?? '',
                        'created_by_id' => auth()->id(),
                        'updated_by_id' => auth()->id(),
                        'team_id' => $teamId,
                    ]);
                }

                $bookingInventory = BookingInventory::create([
                    'booking_item_id' => $bookingItem->id,
                    'booking_detail_id' => $bookingDetail->id,
                    'adults' => (int) ($activity['adults'] ?? 0),
                    'children' => (int) ($activity['children'] ?? 0),
                    'guides' => (int) ($activity['guides'] ?? 0),
                    'pax' => (int) ($activity['adults'] ?? 0) + (int) ($activity['children'] ?? 0),
                    'date' => $activity['booking_date'],
                    'inventory_type_day_id' => $this->resolveInventoryTypeDayId($inventory, $activity['booking_date']),
                    'inventory_time_slot_id' => $inventoryTimeSlot->id,
                    'inventory_override_id' => $overrideRates ? $inventoryOverride?->id : null,
                    'team_id' => $teamId,
                ]);

                BookingFee::create([
                    'booking_item_id' => $bookingItem->id,
                    'booking_detail_id' => $bookingDetail->id,
                    'tot_adults' => $amountAdults,
                    'tot_children' => $amountChildren,
                    'tot_guides' => $amountGuides,
                    'is_voucher' => $validated['redeem_voucher'] ? 1 : 0,
                    'voucher_code' => $validated['redeem_voucher'] ?? '',
                    'is_prepaid_wholesaler_voucher' => $prepaidWholesalerVoucher,
                    'tot_amount' => $amount,
                    'tot_paid' => $prepaidWholesalerVoucher ? $amount : 0,
                    'team_id' => $teamId,
                ]);

                $this->syncBookingPriceLines($bookingItem, $pricing, $activity['booking_date'], $inventoryTimeSlot->start_time, [
                    'team_id' => $teamId,
                    'wholesaler_id' => $wholesalerId,
                    'invoice_discount_id' => $invoiceDiscountId ?: null,
                    'promotion_id' => $promotion?->id,
                    'wholesaler_rate_id' => $appliedWholesalerRateId,
                    'is_prepaid_wholesaler_voucher' => $prepaidWholesalerVoucher,
                    'override_rates' => $overrideRates,
                    'override_reason' => $activity['override_reason'] ?? null,
                ]);

                if (!empty($discountLines)) {
                    $bookingDiscount = BookingDiscount::create([
                        'booking_id' => $booking->id,
                        'booking_item_id' => $bookingItem->id,
                        'final_price_adult' => $rateAdult,
                        'final_price_child' => $rateChild,
                        'final_price_guide' => $rateGuide,
                    ]);
                    foreach ($discountLines as $line) {
                        $bookingDiscount->booking_discount_items()->create([
                            'pax_type' => $line['type'],
                            'discount_id' => $line['discount_id'],
                            'count' => $line['count'],
                            'base_rate' => $line['base_rate'],
                            'final_rate' => $line['final_rate'],
                        ]);
                    }
                }

                if ($index === 0) {
                    $this->createBookingNotes($booking, $bookingItem, $validated);
                }
                $this->logAudit('Booking activity created', $booking, $bookingItem, [
                    'service_id' => $bookingItem->service_id,
                    'season_id' => $bookingItem->season_id,
                    'amount' => $amount,
                ]);

                $totalAmount += $amount;
                $invoiceLines[] = [
                    'season' => $season,
                    'booking_inventory' => $bookingInventory,
                    'promotion' => $promotion,
                    'wholesaler_id' => $wholesalerId,
                    'adults' => (int) ($activity['adults'] ?? 0),
                    'children' => (int) ($activity['children'] ?? 0),
                    'guides' => (int) ($activity['guides'] ?? 0),
                    'rate_adult' => $rateAdult,
                    'rate_child' => $rateChild,
                    'rate_guide' => $rateGuide,
                ];
            }

            foreach (array_unique(array_filter($wholesalerIds)) as $wholesalerId) {
                WholesalerBooking::create([
                    'booking_id' => $booking->id,
                    'wholesaler_id' => $wholesalerId,
                    'consultant_name' => $validated['consultant_name'] ?? '',
                    'consultant_email' => $validated['consultant_email'] ?? '',
                    'consultant_mobile' => $validated['consultant_mobile'] ?? '',
                    'team_id' => $teamId,
                ]);
            }

            $this->refreshBookingPaymentTotals($booking, round($totalAmount, 2));
            $extrasTotal = $this->syncBookingExtras(
                $booking,
                $firstBookingItem,
                $validated,
                (float) collect($activityItems)->sum(fn($item) => (int) ($item['adults'] ?? 0) + (int) ($item['children'] ?? 0) + (int) ($item['guides'] ?? 0))
            );

            $invoiceTypeId = $this->getTypeInvoiceId(TypeInvoice::SLUG_STD);
            $template = InvoiceTemplate::where('is_default', true)
                ->where('type_invoice_id', $invoiceTypeId)
                ->where('team_id', $teamId)
                ->first();
            $invoiceTotal = round($totalAmount + $extrasTotal, 2);
            $amountExVat = round(($invoiceTotal / 1.15), 2);
            $vatAmount = round(($invoiceTotal - $amountExVat), 2);
            $invoice = Invoice::create([
                'booking_id' => $booking->id,
                'gift_voucher_id' => null,
                'invoice_date' => $booking->due_date,
                'due_date' => $booking->due_date,
                'subtotal' => $amountExVat,
                'vat' => $vatAmount,
                'total' => $invoiceTotal,
                'status' => 'draft',
                'invoice_template_id' => $template?->id,
                'type_invoice_id' => $invoiceTypeId,
                'team_id' => $teamId,
            ]);

            foreach ($invoiceLines as $line) {
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'pax_adults' => $line['adults'],
                    'pax_children' => $line['children'],
                    'pax_guides' => $line['guides'],
                    'price_adult' => $line['rate_adult'],
                    'price_child' => $line['rate_child'],
                    'price_guide' => $line['rate_guide'],
                    'team_id' => $teamId,
                    'service_id' => $line['season']->service_id,
                    'season_id' => $line['season']->id,
                    'booking_inventory_id' => $line['booking_inventory']->id,
                    'promotion_id' => $line['promotion']?->id,
                    'wholesaler_id' => $line['wholesaler_id'],
                    'discount_id' => null,
                ]);
            }

            $data = $renderService->invoice($booking->fresh('booking_items'), $customer, $invoice);
            $invoicePdf = Pdf::loadView('invoices.invoice', $data);
            $invoicePdf->setPaper('A4', 'portrait');
            $invoiceFilename = 'invoices/' . $data['invoice']['number'] . '.pdf';
            Storage::disk('public')->put($invoiceFilename, $invoicePdf->output());
            File::create([
                'team_id' => $invoice->team_id,
                'table_name' => 'invoices',
                'table_row_id' => $invoice->id,
                'file_name' => $data['invoice']['number'] . '.pdf',
                'file_type' => 'application/pdf',
                'type_file_id' => 4,
                'path' => $invoiceFilename,
                'booking_id' => $booking->id,
            ]);

            $bookingItems = BookingItem::with([
                'booking.team.file_logo',
                'service',
                'customers',
                'booking_inventory.inventory_time_slot',
                'booking_inventory.inventory_type_day.type_day',
                'booking_fee',
            ])->where('booking_id', $booking->id)->orderBy('id')->get();
            $boardingPassAttachments = [];

            foreach ($bookingItems as $bookingItem) {
                $passData = $this->getPassDetails($bookingItem);
                $html = view('pdfs.boarding-pass', ['data' => $passData])->render();
                $dir = "pass/{$bookingItem->id}";
                $fileName = "{$dir}/boarding_pass_{$bookingItem->id}.pdf";
                $disk = Storage::disk('public');
                $fullPath = $disk->path($fileName);
                $boardingPassAvailable = $disk->exists($fileName);

                if (! $boardingPassAvailable) {
                    $disk->makeDirectory($dir);
                    $boardingPassAvailable = $this->tryGenerateBoardingPassPdf(
                        $html,
                        $fullPath,
                        $booking,
                        $bookingItem
                    );
                }

                if ($boardingPassAvailable) {
                    File::withTrashed()->updateOrCreate(
                        [
                            'booking_id' => $booking->id,
                            'table_name' => 'BookingItem',
                            'table_row_id' => $bookingItem->id,
                            'type_file_id' => 6,
                        ],
                        [
                            'team_id' => $bookingItem->team_id,
                            'file_name' => basename($fileName),
                            'file_type' => 'application/pdf',
                            'path' => $fileName,
                            'deleted_at' => null,
                        ]
                    );
                    $boardingPassAttachments[] = [
                        'data' => $disk->get($fileName),
                        'name' => basename($fileName),
                        'mime' => 'application/pdf',
                    ];
                }
            }

            if ($autoSendInvoice) {
                $documentLabel = $data['document']['label'] ?? 'Invoice';
                Email::create([
                    'sender' => config('mail.from.address'),
                    'receiver' => $validated['lead_email'],
                    'subject' => $documentLabel . ' ' . $data['invoice']['number'],
                    'body' => "Booking {$booking->reference} created.",
                    'attachment_path' => $invoiceFilename,
                    'sent' => true,
                    'sent_at' => now(),
                    'user_id' => auth()->id(),
                    'auditable_type' => 'App\Models\Booking',
                    'auditable_id' => $booking->id,
                    'team_id' => $teamId,
                ]);
                Mail::to($customer->email_address)->send(new BookingMail([
                    'invoice' => [
                        'number' => $booking->reference ?? 'INV-No',
                        'date' => now()->format('Y-m-d'),
                    ],
                    'customer' => [
                        'name' => $customer->full_name,
                    ],
                    'booking' => [
                        'reference' => $booking->reference,
                    ],
                ], array_merge([[
                    'data' => $invoicePdf->output(),
                    'name' => strtolower($documentLabel) . "-{$data['invoice']['number']}.pdf",
                    'mime' => 'application/pdf',
                ]], $boardingPassAttachments)));
            }

            return $booking->fresh();
        });
    }

    public function edit(Request $request, Booking $booking)
    {
        //abort_if(Gate::denies('booking_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $user = auth()->user();

        $booking->load([
            'booking_payments', // :id,booking_id,amount
            'booking_extras',
            'booking_discounts.booking_discount_items.discount',
            'customer',
        ]);

        $requestedBookingItemId = $request->integer('booking_item_id');
        $bookingItemsQuery = BookingItem::withTrashed()->with([
            'service',
            'season',
            'inventory',
            'promotion',
            'wholesaler' => fn ($query) => $query->withTrashed()->select('id', 'name', 'team_id', 'deleted_at'),
            'wholesaler_rate' => fn ($query) => $query->withTrashed()->select('id', 'name', 'wholesaler_id', 'service_id', 'season_id', 'price_adult', 'price_child', 'price_guide', 'bill_back', 'is_prepaid_voucher', 'effective_from', 'effective_to', 'is_active', 'deleted_at', 'team_id'),
            'customers', // :id,name,email,contact_number
            'customer_manifests' => fn ($query) => $query->withTrashed(),
            'customer_manifests.customer.booking_questionnaire', // :id,position,notes,is_indemnity,customer_id,booking_id\
            'booking_infos' => fn ($query) => $query->withTrashed(), // :id,booking_id,type_location_id,location,time,created_at,updated_at,deleted_at
            'customers.booking_questionnaire', // :id,booking_id,customer_id,guide_id,safety_guide_id,type_group_id,fullname,email,signature,birth_date,type_referral,country_id,province_id,is_medical,medical_detail,is_fit,is_agree
            'booking_detail' => fn ($query) => $query->withTrashed(), //:id,booking_id ,start_time,end_time
            'booking_fee' => fn ($query) => $query->withTrashed(), //:id,booking_id,tot_amount
            'booking_extras',
            'booking_inventory' => fn ($query) => $query->withTrashed(), // :id,booking_id,inventory_id
            'booking_inventory.inventory_time_slot' => fn ($query) => $query->withTrashed(),
            'booking_inventory.inventory_override' => fn ($query) => $query->withTrashed(),
            'booking_staff' => fn ($query) => $query->withTrashed(), // :id,booking_id,user_id
            'booking_staff.user', // :id,name,email,contact_number
        ])->where('booking_id', $booking->id);

        if ($requestedBookingItemId) {
            $bookingItemsQuery->where('id', $requestedBookingItemId);
        }

        $booking_items = $bookingItemsQuery->orderBy('id')->firstOrFail();

        if ($booking->relationLoaded('booking_discounts')) {
            $booking->setRelation('booking_discounts', $booking->booking_discounts
                ->filter(fn($discount) => empty($discount->booking_item_id) || (int) $discount->booking_item_id === (int) $booking_items->id)
                ->values());
        }

        $noteDefaults = [];
        if ($booking_items) {
            $noteDefaults = BookingNote::where('booking_id', $booking->id)
                ->where('booking_item_id', $booking_items->id)
                ->whereIn('type', ['invoice_note', 'email_reminder', 'booking_note'])
                ->orderByDesc('created_at')
                ->get()
                ->groupBy('type')
                ->map(fn($notes) => $notes->first()?->note)
                ->toArray();
        }

        $users = User::select('name', 'id')->get();
        $today = now()->toDateString();
        $currentServiceId = $booking_items?->service_id;
        $currentSeasonId = $booking_items?->season_id;
        $status_bookings = TypeBooking::select('name', 'id')->get();
        $currentWholesalerId = $booking_items?->wholesaler_id;
        $currentWholesalerRateId = $booking_items?->wholesaler_rate_id;
        $wholesalers = Wholesaler::withTrashed()
            ->select('id', 'name', 'team_id', 'deleted_at')
            ->where('team_id', auth()->user()->team_id)
            ->where(function ($query) use ($currentWholesalerId) {
                $query->whereNull('deleted_at');
                if ($currentWholesalerId) {
                    $query->orWhere('id', $currentWholesalerId);
                }
            })
            ->get();
        //$services = Service::select('id', 'name')->get();
        $services = Service::select('id', 'name', 'allow_internal_capacity_override', 'duration', 'capacity')
            ->where(function ($query) use ($today, $currentServiceId) {
                $query->whereHas('seasons', function ($subQuery) use ($today) {
                    $subQuery->whereDate('end_date', '>=', $today);
                });
                if ($currentServiceId) {
                    $query->orWhere('id', $currentServiceId);
                }
            })
            ->with([
                'seasons' => function ($query) use ($today, $currentSeasonId) {
                    $query->select('id', 'name', 'start_date', 'end_date', 'service_id', 'rake_rate_adult', 'rake_rate_child', 'rake_rate_guide', 'internal_only', 'allow_internal_price_override', 'status')
                        ->where(function ($subQuery) use ($today, $currentSeasonId) {
                            $subQuery->whereDate('end_date', '>=', $today);
                            if ($currentSeasonId) {
                                $subQuery->orWhere('id', $currentSeasonId);
                            }
                        });
                },
                'seasons.inventory',
                'seasons.inventory.inventory_time_slots',
            ])
            ->get();
        //$seasons = Season::select('id', 'name', 'service_id')->get();
        $seasons = Season::select('start_date', 'id')->get();
        // $inventories = Inventory::select('start_date', 'id')->get();
        $type_affiliates = TypeReferral::select('name', 'id')->get();
        $updated_bies = User::select('name', 'id')->get();
        $customers = Customer::select('full_name as name', 'id')->get();

        $viewMode = $request->input('view_mode', 'week');
        $startDate = Carbon::parse($request->input('start_date', now()));
        $timeslots = Booking::TIME_SLOTS;

        $schedule = [];
        $days = match ($viewMode) {
            'day' => 1,
            'week' => 7,
            'month' => 30,
            default => 7
        };
        $endDate = (clone $startDate)->addDays($days - 1);

        $vouchers = Voucher::select('id', 'voucher_code as name', 'amount', 'note', 'expire_date', 'season_id', 'service_id')->with('season', 'service')->get();
        $discounts = Discount::select('id', 'name', 'applies_to', 'percent_off')->with('services')->get();
        $wholesaler_rates = WholesalerRate::withTrashed()
            ->select('id', 'name', 'wholesaler_id', 'service_id', 'season_id', 'price_adult', 'price_child', 'price_guide', 'bill_back', 'is_prepaid_voucher', 'effective_from', 'effective_to', 'is_active', 'note', 'deleted_at', 'team_id')
            ->where('team_id', auth()->user()->team_id)
            ->where(function ($query) use ($currentWholesalerRateId) {
                $query->whereNull('deleted_at');
                if ($currentWholesalerRateId) {
                    $query->orWhere('id', $currentWholesalerRateId);
                }
            })
            ->where(function ($query) use ($currentWholesalerRateId) {
                $query->whereHas('wholesaler');
                if ($currentWholesalerRateId) {
                    $query->orWhere('id', $currentWholesalerRateId);
                }
            })
            ->with([
                'service',
                'season',
                'wholesaler' => fn ($query) => $query->withTrashed()->select('id', 'name', 'team_id', 'deleted_at'),
            ])
            ->get();
        $promos = Promotion::select('id', 'name', 'promo_code', 'type', 'value', 'params', 'service_id', 'booking_start_date', 'booking_end_date', 'activity_start_date', 'activity_end_date')
            ->with('service')
            ->get();
        $lookups = LookupItem::defaultsForTeam(auth()->user()->team_id);
        $teamId = (int) auth()->user()->team_id;
        abort_if((int) $booking->team_id !== $teamId, 403);

        $settings = LookupItem::settingsForTeam($teamId);
        $countries = Country::select('id', 'name', 'phonecode')
            ->whereNotNull('phonecode')
            ->orderBy('name')
            ->get();
        $this->logPromoDiscountVisibility(
            $currentServiceId ? (int) $currentServiceId : null,
            'booking_edit'
        );

        return Inertia::render('Admin/Bookings/Edit', [
            'wholesalers' => $wholesalers,
            'booking_items' => $booking_items,
            'booking' => $booking,
            'services' => $services,
            'inventories' => $seasons,
            'type_affiliates' => $type_affiliates,
            'updated_bies' => $updated_bies,
            'users' => $users,
            'status_bookings' => $status_bookings,
            'schedule' => $schedule,
            'start_date' => $startDate->toDateString(),
            'view_mode' => $viewMode,
            'days' => collect(CarbonPeriod::create($startDate, $endDate))
                ->map(fn(\Carbon\Carbon $d) => $d->format('D d'))
                ->values(),
            'adults' => 0,
            'children' => 0,
            'guides' => 0,
            'availableTimes' => [],
            'vouchers' => $vouchers,
            'discounts' => $discounts,
            'wholesaler_rates' => $wholesaler_rates,
            'promos' => $promos,
            'lookups' => $lookups,
            'settings' => $settings,
            'countries' => $countries,
            'note_defaults' => $noteDefaults,
        ]);




        // $users = User::pluck('name', 'id')->prepend(trans('global.pleaseSelect'), '');

        // $status_bookings = StatusBooking::pluck('name', 'id')->prepend(trans('global.pleaseSelect'), '');

        // $services = Service::pluck('name', 'id')->prepend(trans('global.pleaseSelect'), '');

        // $seasons = Season::pluck('name', 'id')->prepend(trans('global.pleaseSelect'), '');

        // $inventories = Inventory::pluck('start_date', 'id')->prepend(trans('global.pleaseSelect'), '');


        // $updated_bies = User::pluck('name', 'id')->prepend(trans('global.pleaseSelect'), '');

        // $customers = Customer::pluck('full_name as name', 'id');

        // $booking->load('user', 'status_booking', 'service', 'season', 'inventory', 'updated_by', 'customers', 'team');

        // return view('admin.bookings.edit', compact('booking', 'customers', 'inventories', 'seasons', 'services', 'status_bookings', 'updated_bies', 'users'));
    }
    public function update(UpdateBookingRequest $request, Booking $booking)
    {
        $validated = $request->validate([
            'booking_id' => 'nullable|integer',
            'booking_item_id' => 'nullable|integer|exists:booking_items,id',
            'lead_person' => 'required|string',
            'lead_email' => 'required|email',
            'lead_mobile' => 'required|string',
            'nationality_id' => 'nullable|exists:countries,id',
            'referral_source' => 'nullable|exists:type_referrals,id',
            'selected_slot' => 'required|array',

            'service_id' => 'required|integer',
            'season_id' => 'required|integer',
            'corporate_customer' => 'nullable|boolean',
            'send_sms' => 'nullable|boolean',
            'booking_date' => 'required|date',
            'start_time' => 'required',

            'add_consultant' => 'boolean',
            'consultant_name' => 'string|nullable',
            'consultant_email' => 'email|nullable',
            'consultant_mobile' => 'string|nullable',
            'needs_pickup' => 'boolean',
            'web_booking' => 'boolean',
            'include_media' => 'boolean',
            'override_timeslots' => 'boolean',
            'override_capacity' => 'boolean',
            'override_rates' => 'boolean',
            'exclusive_resource' => 'boolean',

            'invoice_note' => 'string|nullable',
            'email_reminder' => 'string|nullable',
            'booking_note' => 'string|nullable',

            'adults' => 'required|integer|min:0',
            'children' => 'nullable|integer|min:0',
            'guides' => 'nullable|integer|min:0',
            'adult' => 'numeric|nullable',
            'child' => 'numeric|nullable',
            'guide' => 'numeric|nullable',
            'rate_per_adult' => 'numeric|nullable',
            'rate_per_child' => 'numeric|nullable',
            'rate_per_guide' => 'numeric|nullable',
            'booking_total' => 'required|numeric',
            'meal_extra_enabled' => 'nullable|boolean',
            'meal_extra_quantity' => 'nullable|numeric|min:0',
            'meal_extra_unit_price' => 'nullable|numeric|min:0',
            ...$this->bookingExtraValidationRules(),
            'override_reason' => 'required_if:override_rates,1|nullable|string',

            'is_wholesaler' => 'boolean',
            'wholesaler_id' => 'integer|nullable',
            'wholesaler_rate_id' => 'integer|nullable|exists:wholesaler_rates,id',
            'discount_lines' => 'array|nullable',
            'invoice_discount_id' => 'nullable|exists:discounts,id',
            'promoCode' => 'nullable|string',
            'redeem_voucher' => 'string|nullable',
            'pay_later' => 'boolean',
            'send_invoice' => 'boolean',
            'send_quote' => 'boolean',
        ], $this->bookingExtraValidationMessages());
        $teamId = (int) auth()->user()->team_id;
        abort_if((int) $booking->team_id !== $teamId, 403);

        $settings = LookupItem::settingsForTeam($teamId);
        $pickupEnabled = $settings['enable_pickup_dropoff'] ?? true;
        $autoSendInvoiceSetting = $settings['auto_send_invoice_on_booking'] ?? false;
        $autoSendQuoteSetting = $settings['auto_send_quote_on_booking'] ?? false;
        $autoSendInvoice = $this->shouldSendBookingDocument($teamId, $autoSendInvoiceSetting, (bool) ($validated['send_invoice'] ?? false));
        $autoSendQuote = $this->shouldSendBookingDocument($teamId, $autoSendQuoteSetting, (bool) ($validated['send_quote'] ?? false));
        $validated['needs_pickup'] = $pickupEnabled ? ($validated['needs_pickup'] ?? false) : false;

        try {
            DB::transaction(function () use ($validated, $booking, $autoSendInvoice, $autoSendQuote) {
                $bookingItemQuery = BookingItem::with(['booking_detail', 'booking_inventory', 'booking_fee', 'customers'])
                    ->where('booking_id', $booking->id);

                if (!empty($validated['booking_item_id'])) {
                    $bookingItemQuery->where('id', $validated['booking_item_id']);
                }

                $bookingItem = $bookingItemQuery->orderBy('id')->firstOrFail();

                $selectedSlot = $validated['selected_slot'];
                $bookingDate = $validated['booking_date'];

                $season = Season::findOrFail($validated['season_id']);
                $service = Service::findOrFail($season->service_id);
                $overrideCapacity = !empty($validated['override_capacity']);
                if ($overrideCapacity && !(bool) $service->allow_internal_capacity_override) {
                    throw ValidationException::withMessages([
                        'override_capacity' => 'Override capacity is not allowed for this service.',
                    ]);
                }
                $overrideRates = !empty($validated['override_rates']);
                if ($overrideRates && !(bool) $season->allow_internal_price_override) {
                    throw ValidationException::withMessages([
                        'override_rates' => 'Override rates are not allowed for this season.',
                    ]);
                }
                if ($overrideRates) {
                    $validated['promoCode'] = null;
                    $validated['discount_lines'] = [];
                    $validated['wholesaler_id'] = null;
                    $validated['wholesaler_rate_id'] = null;
                    $validated['is_wholesaler'] = false;
                }
                if (!empty($validated['invoice_discount_id'])) {
                    $validated['promoCode'] = null;
                    $validated['discount_lines'] = [];
                    $validated['wholesaler_id'] = null;
                    $validated['wholesaler_rate_id'] = null;
                    $validated['is_wholesaler'] = false;
                }
                $inventory = Inventory::where('season_id', $season->id)->first();
                if (!$inventory) {
                    abort(404, 'This season has no inventory.');
                }
                $overrideTimeSlots = !empty($validated['override_timeslots']);
                if ($overrideTimeSlots && !(bool) $inventory->allow_internal_override) {
                    throw ValidationException::withMessages([
                        'override_timeslots' => 'Override time slots are not allowed for this inventory.',
                    ]);
                }

                $inventoryTimeSlot = InventoryTimeSlot::where('inventory_id', $inventory->id)
                    ->where('start_time', $selectedSlot['time'])
                    ->first();

                if (!$inventoryTimeSlot) {
                    throw ValidationException::withMessages([
                        'start_time' => 'Selected time slot does not exist. Use Override Time Slots to add it.',
                    ]);
                }

                $inventoryTypeDayId = $this->resolveInventoryTypeDayId($inventory, $bookingDate);

                $adultsCount = (int) ($validated['adults'] ?? 0);
                $childrenCount = (int) ($validated['children'] ?? 0);
                if (($adultsCount + $childrenCount) < 1) {
                    throw ValidationException::withMessages([
                        'adults' => 'At least one adult or child is required.',
                    ]);
                }
                if (($adultsCount + $childrenCount) < 1) {
                    throw ValidationException::withMessages([
                        'adults' => 'At least one adult or child is required.',
                    ]);
                }
                $guidesCount = (int) ($validated['guides'] ?? 0);
                $this->assertWholesalerRateExists(
                    $validated['is_wholesaler'] ? ($validated['wholesaler_id'] ?? null) : null,
                    (int) $validated['season_id'],
                    (int) $validated['service_id'],
                    $validated['booking_date'],
                    $validated['is_wholesaler'] ? ($validated['wholesaler_rate_id'] ?? null) : null,
                    true
                );
                $pricing = app(PricingService::class)->calculate([
                    'service_id' => $validated['service_id'],
                    'team_id' => auth()->user()->team_id,
                    'season_id' => $validated['season_id'],
                    'booking_date' => $validated['booking_date'],
                    'wholesaler_id' => $validated['is_wholesaler'] ? ($validated['wholesaler_id'] ?? null) : null,
                    'wholesaler_rate_id' => $validated['is_wholesaler'] ? ($validated['wholesaler_rate_id'] ?? null) : null,
                    'promo_code' => $validated['promoCode'] ?? null,
                    'invoice_discount_id' => $validated['invoice_discount_id'] ?? null,
                    'adults' => $adultsCount,
                    'children' => $childrenCount,
                    'guides' => $guidesCount,
                    'discount_lines' => $validated['discount_lines'] ?? [],
                    'override_rates' => $overrideRates,
                    'override_rate_adult' => $validated['rate_per_adult'] ?? null,
                    'override_rate_child' => $validated['rate_per_child'] ?? null,
                    'override_rate_guide' => $validated['rate_per_guide'] ?? null,
                ]);
                if (!empty($validated['promoCode']) && empty($pricing['applied_promotion'])) {
                    throw ValidationException::withMessages([
                        'promoCode' => 'The selected promo is not valid for this service/date. Please choose another promo or recalculate from rack.',
                    ]);
                }
                $this->assertPricingMatches((float) $validated['booking_total'], (float) $pricing['total_price']);
                $rateAdult = round((float) ($pricing['applied_rates']['adult'] ?? 0), 2);
                $rateChild = round((float) ($pricing['applied_rates']['child'] ?? 0), 2);
                $rateGuide = round((float) ($pricing['applied_rates']['guide'] ?? 0), 2);
                $amount_adults = round((float) ($pricing['totals_by_type']['adult'] ?? 0), 2);
                $amount_children = round((float) ($pricing['totals_by_type']['child'] ?? 0), 2);
                $amount_guides = round((float) ($pricing['totals_by_type']['guide'] ?? 0), 2);
                $discountLines = $pricing['discount_lines'] ?? [];
                $invoiceDiscountId = (int) ($validated['invoice_discount_id'] ?? 0);
                if ($invoiceDiscountId && empty($discountLines)) {
                    $discountLines = collect($pricing['line_items'] ?? [])
                        ->filter(fn($line) => in_array($line['type'] ?? null, ['adult', 'child', 'guide'], true) && (int) ($line['count'] ?? 0) > 0)
                        ->map(fn($line) => [
                            'type' => $line['type'],
                            'count' => (int) ($line['count'] ?? 0),
                            'discount_id' => $invoiceDiscountId,
                            'base_rate' => (float) ($line['base_rate'] ?? 0),
                            'final_rate' => (float) ($line['final_rate'] ?? 0),
                        ])
                        ->values()
                        ->all();
                }
                $requestedPax = $adultsCount + $childrenCount;
                $sameOrReducedSlot = $this->isSameOrReducedBookingSlot(
                    $bookingItem,
                    $bookingDate,
                    $inventoryTimeSlot->id,
                    $requestedPax,
                    (int) $season->service_id
                );
                if ($sameOrReducedSlot && (bool) ($bookingItem->booking_detail?->is_override_capacity ?? false)) {
                    // Preserve legacy/current override approval when staff only edit pricing/notes.
                    $validated['override_capacity'] = true;
                }
                $canOverrideCapacity = !empty($validated['override_capacity']) && (bool) $service->allow_internal_capacity_override;
                if (!$canOverrideCapacity && !$sameOrReducedSlot) {
                    $this->validateSlotCapacity(
                        $service,
                        $bookingDate,
                        $inventoryTimeSlot->id,
                        $requestedPax,
                        auth()->user()->team_id,
                        $bookingItem->id
                    );
                }
                $amount = round((float) ($pricing['total_price'] ?? 0), 2);
                $prepaidWholesalerVoucher = $this->isPrepaidWholesalerVoucher($pricing);
                $appliedWholesalerRateId = $this->appliedWholesalerRateId($pricing);

                $inventoryOverride = null;
                if ($overrideRates) {
                    $overrideTime = $inventoryTimeSlot?->start_time ?? ($selectedSlot['time'] ?? '00:00:00');
                    $overridePayload = [
                        'service_id' => $season->service_id,
                        'season_id' => $season->id,
                        'inventory_id' => $inventory->id,
                        'date' => $bookingDate,
                        'time' => $overrideTime,
                        'capacity_override' => (int) ($service->capacity ?? 0),
                        'price_adult' => (float) ($validated['rate_per_adult'] ?? 0),
                        'price_child' => (float) ($validated['rate_per_child'] ?? 0),
                        'price_guide' => (float) ($validated['rate_per_guide'] ?? 0),
                        'note' => $validated['override_reason'] ?? '',
                        'updated_by_id' => auth()->id(),
                        'team_id' => auth()->user()->team_id,
                    ];
                    $existingOverrideId = $bookingItem->booking_inventory?->inventory_override_id;
                    if ($existingOverrideId) {
                        $inventoryOverride = InventoryOverride::find($existingOverrideId);
                        if ($inventoryOverride) {
                            $inventoryOverride->update($overridePayload);
                        }
                    }
                    if (!$inventoryOverride) {
                        $inventoryOverride = InventoryOverride::create(array_merge($overridePayload, [
                            'created_by_id' => auth()->id(),
                        ]));
                    }
                }

                $customer = $bookingItem->customers->firstWhere('pivot.is_lead', 1);
                if (!$customer && $booking->customer_id) {
                    $customer = Customer::find($booking->customer_id);
                }
                if (!$customer) {
                    $customer = Customer::create([
                        'email_address' => $validated['lead_email'],
                        'full_name' => $validated['lead_person'],
                        'contact_number' => $validated['lead_mobile'],
                        'nationality_id' => $validated['nationality_id'] ?? null,
                    ]);
                } else {
                    $customerUpdates = [
                        'email_address' => $validated['lead_email'],
                        'full_name' => $validated['lead_person'],
                        'contact_number' => $validated['lead_mobile'],
                        'nationality_id' => $validated['nationality_id'] ?? null,
                    ];
                    $customer->update($customerUpdates);
                }

                $booking->update([
                    'lead_name' => $customer->full_name,
                    'customer_id' => $customer->id,
                ]);

                $promotion = !empty($validated['promoCode'])
                    ? Promotion::where('promo_code', $validated['promoCode'])->first()
                    : null;

                $bookingItem->update([
                    'service_id' => $season->service_id,
                    'season_id' => $season->id,
                    'inventory_id' => $inventory->id,
                    'pax_adults' => $adultsCount,
                    'pax_children' => $childrenCount,
                    'pax_guides' => $guidesCount,
                    'price_adult' => $rateAdult,
                    'price_child' => $rateChild,
                    'price_guide' => $rateGuide,
                    'promotion_id' => $promotion?->id,
                    'wholesaler_id' => $validated['wholesaler_id'],
                    'wholesaler_rate_id' => $appliedWholesalerRateId,
                ]);

                DB::table('booking_items_customer')
                    ->where('booking_item_id', $bookingItem->id)
                    ->update(['is_lead' => 0]);
                $bookingItem->customers()->syncWithoutDetaching([
                    $customer->id => [
                        'team_id' => auth()->user()->team_id,
                        'is_lead' => 1,
                    ],
                ]);

                $bookingDetailData = [
                    'booking_item_id' => $bookingItem->id,
                    'is_wholesaler_booking' => $validated['is_wholesaler'],
                    'is_needs_pickup' => $validated['needs_pickup'],
                    'is_web_booking' => $validated['web_booking'],
                    'is_videos_photos' => $validated['include_media'],
                    'is_exclusive_resource_use' => $validated['exclusive_resource'],
                    'is_override_capacity' => $validated['override_capacity'] ?? false,
                    'is_override_time_slots' => $validated['override_timeslots'],
                    'referral_source_id' => $validated['referral_source'] ?? null,
                    'team_id' => auth()->user()->team_id,
                ];
                if ($bookingItem->booking_detail) {
                    $bookingItem->booking_detail->update($bookingDetailData);
                    $bookingDetail = $bookingItem->booking_detail;
                } else {
                    $bookingDetail = BookingDetail::create($bookingDetailData);
                }

                if ($validated['is_wholesaler']) {
                    WholesalerBooking::updateOrCreate(
                        [
                            'booking_id' => $booking->id,
                        ],
                        [
                            'wholesaler_id' => $validated['wholesaler_id'],
                            'consultant_name' => $validated['consultant_name'] ?? '',
                            'consultant_email' => $validated['consultant_email'] ?? '',
                            'consultant_mobile' => $validated['consultant_mobile'] ?? '',
                            'team_id' => auth()->user()->team_id,
                        ]
                    );
                } else {
                    WholesalerBooking::where('booking_id', $booking->id)->delete();
                }

                $bookingInventoryData = [
                    'booking_item_id' => $bookingItem->id,
                    'booking_detail_id' => $bookingDetail->id,
                    'adults' => $adultsCount,
                    'children' => $childrenCount,
                    'guides' => $guidesCount,
                    'pax' => $adultsCount + $childrenCount,
                    'date' => $bookingDate,
                    'inventory_type_day_id' => $inventoryTypeDayId,
                    'inventory_time_slot_id' => $inventoryTimeSlot?->id,
                    'inventory_override_id' => $overrideRates ? $inventoryOverride?->id : null,
                    'team_id' => auth()->user()->team_id,
                ];
                if ($bookingItem->booking_inventory) {
                    $bookingItem->booking_inventory->update($bookingInventoryData);
                    $bookingInventory = $bookingItem->booking_inventory;
                } else {
                    $bookingInventory = BookingInventory::create($bookingInventoryData);
                }

                $bookingFeeData = [
                    'booking_item_id' => $bookingItem->id,
                    'booking_detail_id' => $bookingDetail->id,
                    'tot_adults' => $amount_adults,
                    'tot_children' => $amount_children,
                    'tot_guides' => $amount_guides,
                    'is_voucher' => $validated['redeem_voucher'] ? 1 : 0,
                    'voucher_code' => $validated['redeem_voucher'] ?? '',
                    'is_prepaid_wholesaler_voucher' => $prepaidWholesalerVoucher,
                    'tot_amount' => $amount,
                    'team_id' => auth()->user()->team_id,
                ];
                if ($bookingItem->booking_fee) {
                    if ($prepaidWholesalerVoucher) {
                        $bookingFeeData['tot_paid'] = $amount;
                    } elseif (
                        (bool) ($bookingItem->booking_fee->is_prepaid_wholesaler_voucher ?? false)
                        && !BookingPayment::where('booking_id', $booking->id)->exists()
                    ) {
                        // A prepaid voucher allocation is synthetic, not a received payment row.
                        // If the booking is corrected away from that rate, clear the synthetic paid value.
                        $bookingFeeData['tot_paid'] = 0;
                    } else {
                        // Editing price/rate must not reverse payment state. Refund/payment correction is a deliberate payment flow.
                        $existingPaid = round((float) ($bookingItem->booking_fee->tot_paid ?? 0), 2);
                        $bookingFeeData['tot_paid'] = $existingPaid;
                    }
                    $bookingItem->booking_fee->update($bookingFeeData);
                } else {
                    $bookingFeeData['tot_paid'] = $prepaidWholesalerVoucher ? $amount : 0;
                    BookingFee::create($bookingFeeData);
                }

                $this->syncBookingPriceLines($bookingItem, $pricing, $bookingDate, $inventoryTimeSlot->start_time, [
                    'team_id' => auth()->user()->team_id,
                    'wholesaler_id' => $validated['is_wholesaler'] ? ($validated['wholesaler_id'] ?? null) : null,
                    'invoice_discount_id' => $validated['invoice_discount_id'] ?? null,
                    'promotion_id' => $promotion?->id,
                    'wholesaler_rate_id' => $appliedWholesalerRateId,
                    'is_prepaid_wholesaler_voucher' => $prepaidWholesalerVoucher,
                    'override_rates' => $overrideRates,
                    'override_reason' => $validated['override_reason'] ?? null,
                ]);
                $this->syncBookingExtras(
                    $booking,
                    $bookingItem,
                    $validated,
                    (float) ($adultsCount + $childrenCount + $guidesCount)
                );

                $this->createBookingNotes($booking, $bookingItem, $validated);
                $this->logAudit('Booking updated', $booking, $bookingItem, [
                    'service_id' => $bookingItem->service_id,
                    'season_id' => $bookingItem->season_id,
                    'amount' => $amount,
                ]);

                if (!empty($discountLines)) {
                    $booking_discount = BookingDiscount::updateOrCreate(
                        [
                            'booking_id' => $booking->id,
                            'booking_item_id' => $bookingItem->id,
                        ],
                        [
                            'final_price_adult' => $rateAdult,
                            'final_price_child' => $rateChild,
                            'final_price_guide' => $rateGuide,
                        ]
                    );
                    $booking_discount->booking_discount_items()->delete();
                    foreach ($discountLines as $line) {
                        $booking_discount->booking_discount_items()->updateOrCreate(
                            [
                                'pax_type' => $line['type'],
                                'discount_id' => $line['discount_id'],
                            ],
                            [
                                'count' => $line['count'],
                                'base_rate' => $line['base_rate'],
                                'final_rate' => $line['final_rate'],
                            ]
                        );
                    }
                } else {
                    $existingDiscount = BookingDiscount::where('booking_id', $booking->id)
                        ->where(function ($query) use ($bookingItem) {
                            $query->where('booking_item_id', $bookingItem->id)
                                ->orWhereNull('booking_item_id');
                        })
                        ->first();
                    if ($existingDiscount) {
                        $existingDiscount->booking_discount_items()->delete();
                        $existingDiscount->delete();
                    }
                }

                $invoiceBookingItems = BookingItem::with([
                    'booking_fee',
                    'booking_inventory',
                    'promotion',
                ])
                    ->where('booking_id', $booking->id)
                    ->get();
                $parentTotal = round((float) $invoiceBookingItems->sum(fn($item) => (float) ($item->booking_fee?->tot_amount ?? 0)), 2);
                $extrasTotal = $this->bookingExtrasTotal($booking);
                $this->refreshBookingPaymentTotals($booking, $parentTotal, [
                    'due_date' => $invoiceBookingItems
                        ->pluck('booking_inventory.date')
                        ->filter()
                        ->sort()
                        ->first() ?? $bookingDate,
                ]);

                $invoiceTypeId = $this->getTypeInvoiceId(TypeInvoice::SLUG_STD);
                $existingInvoiceIds = Invoice::withTrashed()
                    ->where('booking_id', $booking->id)
                    ->when($invoiceTypeId, fn($query) => $query->where('type_invoice_id', $invoiceTypeId))
                    ->pluck('id');
                if ($existingInvoiceIds->isNotEmpty()) {
                    InvoiceItem::whereIn('invoice_id', $existingInvoiceIds)->delete();
                    Invoice::whereIn('id', $existingInvoiceIds)->delete();
                }

                File::where('booking_id', $booking->id)
                    ->where('table_name', 'BookingItem')
                    ->where('type_file_id', 6)
                    ->where('table_row_id', $bookingItem->id)
                    ->delete();

                if ($existingInvoiceIds->isNotEmpty()) {
                    File::where('booking_id', $booking->id)
                        ->where('table_name', 'invoices')
                        ->where('type_file_id', 4)
                        ->whereIn('table_row_id', $existingInvoiceIds)
                        ->delete();
                }

                // TODO: re-enable template-driven invoices when clients are ready.
                $template = InvoiceTemplate::where('is_default', true)
                    ->where('type_invoice_id', $invoiceTypeId)
                    ->where('team_id', auth()->user()->team_id)
                    ->first();
                $invoiceTotal = round($parentTotal + $extrasTotal, 2);
                $amountExVat = round(($invoiceTotal / 1.15), 2);
                $vatAmount = round(($invoiceTotal - $amountExVat), 2);
                $invoice = Invoice::create([
                    'booking_id'     => $booking->id,
                    'gift_voucher_id'    => null,
                    'invoice_date'   => $bookingDate,
                    'due_date'       => $booking->due_date,
                    'subtotal'       => $amountExVat,
                    'vat'            => $vatAmount,
                    'total'          => $invoiceTotal,
                    'status'         => 'draft',
                    'invoice_template_id'    => $template?->id,
                    'type_invoice_id' => $invoiceTypeId,
                    'team_id'        => auth()->user()->team_id,

                ]);

                foreach ($invoiceBookingItems as $invoiceBookingItem) {
                    InvoiceItem::create([
                        'invoice_id'     => $invoice->id,
                        'pax_adults'     => (int) ($invoiceBookingItem->pax_adults ?? 0),
                        'pax_children'   => (int) ($invoiceBookingItem->pax_children ?? 0),
                        'pax_guides'     => (int) ($invoiceBookingItem->pax_guides ?? 0),
                        'price_adult'    => (float) ($invoiceBookingItem->price_adult ?? 0),
                        'price_child'    => (float) ($invoiceBookingItem->price_child ?? 0),
                        'price_guide'    => (float) ($invoiceBookingItem->price_guide ?? 0),
                        'team_id'        => auth()->user()->team_id,
                        'service_id'     => $invoiceBookingItem->service_id,
                        'season_id'      => $invoiceBookingItem->season_id,
                        'booking_inventory_id' => $invoiceBookingItem->booking_inventory?->id,
                        'promotion_id'   => $invoiceBookingItem->promotion?->id,
                        'wholesaler_id'  => $invoiceBookingItem->wholesaler_id,
                        'discount_id'    => null,
                    ]);
                }

                $renderService = app(RendererService::class);
                $data = $renderService->invoice($booking->fresh(['booking_items', 'team']), $customer, $invoice);
                $invoicePdf = Pdf::loadView('invoices.invoice', $data);
                $invoicePdf->setPaper('A4', 'portrait');

                $invoiceFilename = 'invoices/' . $data['invoice']['number'] . '.pdf';
                Storage::disk('public')->put($invoiceFilename, $invoicePdf->output());
                $documentLabel = $data['document']['label'] ?? 'Invoice';
                $documentLabelLower = strtolower($documentLabel);
                $reminderContent = !empty($validated['email_reminder'])
                    ? "<p><strong>Reminder</strong></p><p>{$validated['email_reminder']}</p>"
                    : '';
                $content = "
                        <p>Hello {$customer->full_name},</p>
                        <p>Your booking has been updated. Please review your updated invoice.</p>
                        <p>Thank you for choosing Canopy Tours.</p>
                        <p>Your booking reference is {$booking->reference}.</p>
                        {$reminderContent}
                        <p>Please contact us if you have any questions.</p>";
                if ($autoSendInvoice) {
                    Email::create([
                        'sender'         => config('mail.from.address'),
                        'receiver'       => $validated['lead_email'],
                        'subject'        => $documentLabel . ' ' . $data['invoice']['number'],
                        'body'           => strip_tags($content),
                        'attachment_path' => $invoiceFilename,
                        'sent'           => true,
                        'sent_at'        => now(),
                        'user_id'        => auth()->user()->id,
                        'auditable_type' => 'App\Models\Booking',
                        'auditable_id'   => $booking->id,
                        'team_id'        => auth()->user()->team_id,
                    ]);
                    $this->logAudit('Email sent (invoice)', $booking, $bookingItem, [
                        'subject' => $documentLabel . ' ' . $data['invoice']['number'],
                        'receiver' => $validated['lead_email'],
                        'attachment' => $invoiceFilename,
                    ]);
                }
                File::create([
                    'team_id'      => $invoice->team_id,
                    'table_name'   => 'invoices',
                    'table_row_id' => $invoice->id,
                    'file_name'    => $data['invoice']['number'] . '.pdf',
                    'file_type'    => "application/pdf",
                    'type_file_id' => 4,
                    'path'         => $invoiceFilename,
                    'booking_id'   => $booking->id,
                ]);
                if ($autoSendQuote) {
                    $quoteTypeId = $this->getTypeInvoiceId(TypeInvoice::SLUG_QUOTE);
                    // TODO: re-enable template-driven quotes when clients are ready.
                    $quoteTemplate = InvoiceTemplate::where('is_default', true)
                        ->where('type_invoice_id', $quoteTypeId)
                        ->where('team_id', auth()->user()->team_id)
                        ->first();
                    $quoteInvoice = Invoice::create([
                        'booking_id'     => $booking->id,
                        'gift_voucher_id'    => null,
                        'invoice_date'   => $bookingDate,
                        'due_date'       => $bookingDate,
                        'subtotal'       => $amountExVat,
                        'vat'            => $vatAmount,
                        'total'          => $invoiceTotal,
                        'status'         => 'draft',
                        'invoice_template_id'    => $quoteTemplate?->id,
                        'type_invoice_id' => $quoteTypeId,
                        'team_id'        => auth()->user()->team_id,
                    ]);

                    InvoiceItem::create([
                        'invoice_id'     => $quoteInvoice->id,
                        'pax_adults'     => (int) ($validated['adults'] ?? 0),
                        'pax_children'   => (int) ($validated['children'] ?? 0),
                        'pax_guides'     => (int) ($validated['guides'] ?? 0),
                        'price_adult'    => $rateAdult,
                        'price_child'    => $rateChild,
                        'price_guide'    => $rateGuide,
                        'team_id'        => auth()->user()->team_id,
                        'service_id'     => $season->service_id,
                        'season_id'      => $season->id,
                        'booking_inventory_id' => $bookingInventory?->id,
                        'promotion_id'   => $promotion ? $promotion->id : null,
                        'wholesaler_id'  => $validated['wholesaler_id'],
                        'discount_id'    => null,
                    ]);

                    $quoteData = $renderService->invoice($booking, $customer, $quoteInvoice);
                    $quotePdf = Pdf::loadView('invoices.invoice', $quoteData);
                    $quotePdf->setPaper('A4', 'portrait');
                    $quoteFilename = 'quotes/' . $quoteData['invoice']['number'] . '.pdf';
                    Storage::disk('public')->put($quoteFilename, $quotePdf->output());

                    Email::create([
                        'sender'         => config('mail.from.address'),
                        'receiver'       => $validated['lead_email'],
                        'subject'        => ($quoteData['document']['label'] ?? 'Quote') . ' ' . $quoteData['invoice']['number'],
                        'body'           => strip_tags($content),
                        'attachment_path' => $quoteFilename,
                        'sent'           => true,
                        'sent_at'        => now(),
                        'user_id'        => auth()->user()->id,
                        'auditable_type' => 'App\Models\Booking',
                        'auditable_id'   => $booking->id,
                        'team_id'        => auth()->user()->team_id,
                    ]);
                    $this->logAudit('Email sent (quote)', $booking, $bookingItem, [
                        'subject' => ($quoteData['document']['label'] ?? 'Quote') . ' ' . $quoteData['invoice']['number'],
                        'receiver' => $validated['lead_email'],
                        'attachment' => $quoteFilename,
                    ]);

                    File::create([
                        'team_id'      => $quoteInvoice->team_id,
                        'table_name'   => 'invoices',
                        'table_row_id' => $quoteInvoice->id,
                        'file_name'    => $quoteData['invoice']['number'] . '.pdf',
                        'file_type'    => "application/pdf",
                        'type_file_id' => 4,
                        'path'         => $quoteFilename,
                        'booking_id'   => $booking->id,
                    ]);

                    Mail::to($customer->email_address)->send(new BookingMail($quoteData, [
                        [
                            'data' => $quotePdf->output(),
                            'name' => strtolower($quoteData['document']['label'] ?? 'quote') . "-{$quoteData['invoice']['number']}.pdf",
                            'mime' => 'application/pdf',
                        ],
                    ]));
                }

                $bookingItem = BookingItem::with(
                    'booking',
                    'booking.team',
                    'booking.team.file_logo',
                    'customers',
                    'booking_inventory.inventory_time_slot',
                    'booking_inventory.inventory_type_day.type_day',
                    'booking_fee'
                )->where('booking_id', $booking->id)
                    ->where('id', $bookingItem->id)
                    ->first();

                $passData = $this->getPassDetails($bookingItem);
                $html = view('pdfs.boarding-pass', ['data' => $passData])->render();
                $dir = "pass/{$bookingItem->id}";
                $fileName = "{$dir}/boarding_pass_{$bookingItem->id}.pdf";
                $disk = Storage::disk('public');
                $fullPath = $disk->path($fileName);
                $disk->makeDirectory($dir);
                $boardingPassAvailable = $this->tryGenerateBoardingPassPdf(
                    $html,
                    $fullPath,
                    $booking,
                    $bookingItem
                );
                if (! $boardingPassAvailable) {
                    // Never leave stale or partially overwritten pass content available after an edit.
                    $disk->delete($fileName);
                }

                if ($autoSendInvoice && $boardingPassAvailable) {
                    Email::create([
                        'sender'         => config('mail.from.address'),
                        'receiver'       => $customer->email_address,
                        'subject'        => 'Your Boarding Pass - ' . $documentLabel . ' ' . $data['invoice']['number'],
                        'body'           => strip_tags($content),
                        'attachment_path' => $fileName,
                        'sent'           => true,
                        'sent_at'        => now(),
                        'user_id'        => auth()->user()->id,
                        'auditable_type' => BookingItem::class,
                        'auditable_id'   => $bookingItem->id,
                        'team_id'        => $bookingItem->team_id,
                    ]);
                }
                if ($boardingPassAvailable) {
                    File::create([
                        'team_id'      => $bookingItem->team_id,
                        'table_name'   => 'BookingItem',
                        'table_row_id' => $bookingItem->id,
                        'file_name'    =>  $fileName,
                        'file_type'    => "application/pdf",
                        'type_file_id' => 6,
                        'path'         => $fileName,
                        'booking_id'   => $booking->id,
                    ]);
                }
                $attachments = [
                    [
                        'data' => $invoicePdf->output(),
                        'name' => "{$documentLabelLower}-{$data['invoice']['number']}.pdf",
                        'mime' => 'application/pdf',
                    ],
                ];
                if ($boardingPassAvailable) {
                    $attachments[] = [
                        'data' => file_get_contents($fullPath),
                        'name' => $fileName,
                        'mime' => 'application/pdf',
                    ];
                }
                $messageData = [
                    'invoice' => [
                        'number' => $booking->reference ?? 'INV-No',
                        'date' => now()->format('Y-m-d'),
                    ],
                    'customer' => [
                        'name' => $customer->full_name,
                    ],
                    'booking' => [
                        'reference' => $booking->reference,
                    ],
                ];

                if ($autoSendInvoice) {
                    Mail::to($customer->email_address)->send(new BookingMail($messageData, $attachments));
                }
            });

            $locations = TypeLocation::pluck('id', 'name');
            if (!$pickupEnabled) {
                $locations = $locations->reject(function ($id, $name) {
                    $label = strtolower((string) $name);
                    return in_array((int) $id, [1, 4], true)
                        || str_contains($label, 'pickup')
                        || str_contains($label, 'drop');
                });
            }
            $booking_infos = [];
            foreach ($locations as $key => $type_id) {
                $location = $request->input("{$key}_location");
                $time     = $request->input("{$key}_time");
                $meridiem = $request->input("{$key}_meridiem"); // Optional â€” only needed for pickup

                if ($location && $time) {
                    $booking_infos[] = [
                        'booking_id'       => $booking->id,
                        'type_location_id' => $type_id,
                        'location'         => $location,
                        'time'             => $time,
                        'meridiem'         => $meridiem,
                    ];
                }
            }
            foreach ($booking_infos as $info) {
                BookingInfo::updateOrCreate(
                    [
                        'booking_id' => $info['booking_id'],
                        'type_location_id' => $info['type_location_id'],
                    ],
                    $info
                );
            }

            return redirect()
                ->route('admin.bookings.index')
                ->with('success', "Booking {$booking->reference} updated successfully.");
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors([
                'promoCode' => $e->getMessage(),
            ])->withInput();
        } catch (\Throwable $e) {
            Log::error('Booking update failed and rolled back', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'input' => $validated,
            ]);

            return back()->with([
                'error' => 'Something went wrong while updating this booking. Please try again.',
            ])->withInput();
        }
    }

    private function tryGenerateBoardingPassPdf(
        string $html,
        string $fullPath,
        Booking $booking,
        BookingItem $bookingItem
    ): bool {
        if (!config('browsershot.admin_booking_boarding_pass_enabled', false)) {
            Log::warning('Automatic admin booking boarding-pass generation is disabled; booking will continue.', [
                'booking_id' => $booking->id,
                'booking_item_id' => $bookingItem->id,
            ]);

            return false;
        }

        try {
            $chromePath = config('browsershot.chrome_path');
            if (empty($chromePath)) {
                Log::warning('Browsershot chrome path not resolved; using default detection.', [
                    'booking_id' => $booking->id,
                    'booking_item_id' => $bookingItem->id,
                ]);
            }

            $shot = Browsershot::html($html);
            if (!empty($chromePath)) {
                $shot->setChromePath($chromePath);
            }
            if (config('browsershot.no_sandbox', false)) {
                $shot->noSandbox();
            }
            $shot->format('A4')
                ->showBackground()
                ->margins(0, 0, 0, 0)
                ->scale(1.0)
                ->timeout(60000)
                ->save($fullPath);

            if (is_file($fullPath)) {
                return true;
            }

            Log::error('Boarding-pass PDF generation completed without creating a file; booking will continue.', [
                'booking_id' => $booking->id,
                'booking_item_id' => $bookingItem->id,
            ]);
        } catch (\Throwable $e) {
            Log::error('Boarding-pass PDF generation failed; booking will continue without it.', [
                'booking_id' => $booking->id,
                'booking_item_id' => $bookingItem->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }

        return false;
    }

    public function getPassDetails($bookingItem)
    {
        // Mirror PaymentController boarding pass data for internal emails
        $seatsBooked = $bookingItem?->booking_inventory?->pax ?? 0;
        $basePassData = [
            'flightName' => $bookingItem->booking->team->name,
            'location' => optional($bookingItem->service)->name ?? $bookingItem->booking->team->name,
            'address' => '',
            'passenger' => $bookingItem->booking->lead_name,
            'date' => $bookingItem->booking_inventory->date,
            'time' => optional($bookingItem->booking_inventory->inventory_time_slot)->start_time,
            'seat' => $bookingItem->booking->reference,
            'seats_booked' => $seatsBooked,
            'boarding_time' => optional($bookingItem->booking_inventory->inventory_time_slot)->start_time,
            'booking_no' => $bookingItem->booking->reference,
            'flight' => $bookingItem->booking->team->name,
            'passenger_name' => $bookingItem->booking->lead_name,
            'footer' => '',
            'sections' => [],
        ];

        $teamId = $bookingItem->booking->team_id;
        $serviceId = $bookingItem->service_id;
        $seasonId = $bookingItem->season_id;

        $template = null;
        if ($teamId) {
            $template = BoardingPassTemplate::with(['sections' => function ($query) {
                $query->where('is_active', true)->orderBy('sort_order');
            }])
                ->where('team_id', $teamId)
                ->where('is_active', true)
                ->when($serviceId, fn($q) => $q->where(function ($qq) use ($serviceId) {
                    $qq->whereNull('service_id')->orWhere('service_id', $serviceId);
                }))
                ->when($seasonId, fn($q) => $q->where(function ($qq) use ($seasonId) {
                    $qq->whereNull('season_id')->orWhere('season_id', $seasonId);
                }))
                ->orderByRaw('season_id is null')
                ->orderByRaw('service_id is null')
                ->first();

            if (!$template && !$serviceId && !$seasonId) {
                $template = BoardingPassTemplate::with(['sections' => function ($query) {
                    $query->where('is_active', true)->orderBy('sort_order');
                }])
                    ->where('team_id', $teamId)
                    ->where('is_active', true)
                    ->whereNull('service_id')
                    ->whereNull('season_id')
                    ->where('is_default', true)
                    ->first();
            }

            if (!$template && !$serviceId && !$seasonId) {
                $this->alertMissingBoardingPassTemplate($teamId, $bookingItem);
            }
        }

        if ($template) {
            $sections = $template->sections
                ->map(function ($section) {
                    return [
                        'title' => $section->title,
                        'icon' => $section->icon_path,
                        'items' => is_array($section->items) ? $section->items : [],
                    ];
                })
                ->values()
                ->all();

            return array_merge($basePassData, [
                'location' => $template->location ?? $basePassData['location'],
                'address' => $template->address ?? '',
                'footer' => $template->footer ?? '',
                'sections' => $sections,
            ]);
        }

        switch ($bookingItem->booking->team->name) {
            case 'Tsitsikamma':
                return array_merge($basePassData, [
                    'flightName' => $bookingItem->booking->team->name,
                    'location' => 'Tsitsikamma Canopy Tour',
                    'address' => 'Tsitsikamma Indigenous Forest, Storms River',
                    'passenger' => $bookingItem->booking->lead_name,
                    'date' => $bookingItem->booking_inventory->date,
                    'time' => $bookingItem->booking_inventory->inventory_time_slot->start_time,
                    'seat' => $bookingItem->booking->reference,
                    'boarding_time' => $bookingItem->booking_inventory->inventory_time_slot->start_time,
                    'booking_no' => $bookingItem->booking->reference,
                    'flight' => $bookingItem->booking->team->name,
                    'passenger_name' => $bookingItem->booking->lead_name,
                    'footer' => 'Please note:  A Canopy Tour is an adventure activity and does come with risks. Although every effort is taken by the Canopy Tours and our staff to ensure your safety, we request that you please follow all instructions given to you by our staff either in the briefing or on the system itself.  Any non compliance to safety and or rules and polocies may result in a person being removed from the tour at anytime, at which time no refund will be given.',
                    'sections' => [
                        [
                            'title' => 'Tour Includes',
                            'icon' => '/images/icons/tour.png',
                            'items' => [
                                'All equipment and training.',
                                'A short 4x4 trip to the drop off point.',
                                'A 2.5 - 3 hour fully guided forest canopy zipline adventure along 10 elevated platforms.',
                                'Small exclusive groups of 8â€“10 people.',
                                '2x fully trained Canopy Tour facilitators will join you on each tour.'
                            ]
                        ],
                        [
                            'title' => 'Arrival',
                            'icon' => '/images/icons/location.png',
                            'items' => [
                                'Please arrive at 20 min BEFORE your tour time.',
                                'Allow sufficient travel time - the tour will start promptly and late guests cannot be accommodated.',
                                'Once the safety briefing begins late guests cannot join and the tour will be considered missed.'
                            ]
                        ],
                        [
                            'title' => 'What to Bring',
                            'icon' => '/images/icons/tshirt.png',
                            'items' => [
                                'Rain jacket or rain poncho on rainy days.',
                                'A small pouch or small sling bag for your phone, should you want to take photos.'
                            ]
                        ],
                        [
                            'title' => 'Weather',
                            'icon' => '/images/icons/cloud.png',
                            'items' => [
                                'Tours are still run in the rain and will only be stopped/cancelled if lightning in the near vicinity.',
                                'Notify the team 24 hours prior to your tour if you want to move or cancel your tour.'
                            ]
                        ],
                        [
                            'title' => 'Restrictions',
                            'icon' => '/images/icons/restrictions.png',
                            'items' => [
                                'This is an adventure activity requiring moderate fitness.',
                                'Recommended weight limit: 120 kg per person.',
                                'Limit is based on harness size and strap circumference. (Mens size 44 jean should fit)'
                            ]
                        ],
                        [
                            'title' => 'Tandems / Children',
                            'icon' => '/images/icons/family.png',
                            'items' => [
                                'We can offer 2 tandems per tour.',
                                'Tandems for guests under 50 kg only.',
                                'Email: adventure@gardenroute.co.za for children under 9 years.',
                                'Minimum age: 5 years old.'
                            ]
                        ],
                        [
                            'title' => 'Further Info',
                            'icon' => '/images/icons/info.png',
                            'items' => [
                                'Tips aren’t required but appreciated.',
                                'Extra snacks and drinks available before and after your tour.',
                                'Wi-Fi available at the base.',
                                'Bring a card — no cash accepted.'
                            ]
                        ],
                        [
                            'title' => 'Cancellation / Refunds',
                            'icon' => '/images/icons/refund.png',
                            'items' => [
                                '100% refund for cancellations 24+ hours before the tour.',
                                'No refund for late arrivals or missed tours.',
                                'If the company cancels, you receive a full refund.',
                                'Third-party refunds handled through the agent.'
                            ]
                        ],
                    ]
                ]);
            case 'Drakensberg':
                return array_merge($basePassData, [
                    'flightName' => $bookingItem->booking->team->name,
                    'location' => 'Drakensberg Canopy Tour',
                    'address' => 'Drakensberg Sun Property, R160 off the R600, Cathkin Park Central Drakensberg, 3340',
                    'passenger' => $bookingItem->booking->lead_name,
                    'date' =>  $bookingItem->booking_inventory->date,
                    'time' => $bookingItem->booking_inventory->inventory_time_slot->start_time,
                    'seat' => $bookingItem->booking->reference,
                    'boarding_time' => $bookingItem->booking_inventory->inventory_time_slot->start_time,
                    'booking_no' => $bookingItem->booking->reference,
                    'flight' => $bookingItem->booking->team->name,
                    'passenger_name' => $bookingItem->booking->lead_name,
                    'footer' => 'Please note:  A Canopy Tour is an adventure activity and does come with risks. Although every effort is taken by the Canopy Tours and our staff to ensure your safety, we request that you please follow all instructions given to you by our staff either in the briefing or on the system itself.  Any non compliance to safety and or rules and polocies may result in a person being removed from the tour at anytime, at which time no refund will be given.',
                    'sections' => [
                        [
                            'title' => 'Tour Includes',
                            'icon' => '/images/icons/tour.png',
                            'items' => [
                                'All equipment and training.',
                                'A 2,5km 4x4 drive, from base to the start point and from our finish point back to base.',
                                'A 2.5 - 3 hour fully guided forest canopy zipline adventure along 11 elevated ziplines.',
                                'Groups of up to 10 people at a time, however bigger groups can be accommodated by arrangement.',
                                '2x fully trained Drakensberg Canopy Tour facilitators will join you on each tour to ensure your safe and well looked after.',
                                'A bottle of water and a KitKat to keep you hydrated and your energy levels up.'
                            ]
                        ],
                        [
                            'title' => 'Arrival',
                            'icon' => '/images/icons/location.png',
                            'items' => [
                                'Please arrive at least 20 - 30min BEFORE your tour time.',
                                'Please ensure you arrive by the requested time, as late guests may be disappointed when we are unable to accommodate them.',
                                'Once the safety briefing begins late guests might not be able to join and the tour could be considered missed.'
                            ]
                        ],
                        [
                            'title' => 'What to Bring',
                            'icon' => '/images/icons/tshirt.png',
                            'items' => [
                                'Comfortable, weather appropriate clothing and closed walking shoes.',
                                'Rain jacket on rainy days.',
                                'You may bring your phone (at own risk). Please ensure you have zip up pockets or ask at reception for options.'
                            ]
                        ],
                        [
                            'title' => 'CBD Transfers',
                            'icon' => '/images/icons/car.png',
                            'items' => [
                                'If booked, be ready at your transfer departure time.',
                                'Transfers are operated by an external supplier.',
                                'Contact us if you have not been contacted by the transfer driver.'
                            ]
                        ],
                        [
                            'title' => 'Weather',
                            'icon' => '/images/icons/cloud.png',
                            'items' => [
                                'Tours are mildly weather-dependent but operate in rain or shine.',
                                'The weather is monitored closely — tours may be postponed or cancelled due to severe weather and specifically if there is lightning in the immediate area.',
                                'Weather changes quickly; contact the team if uncertain.',
                                'Notify the team 24 hours in advance if you want to move or cancel your tour.'
                            ]
                        ],
                        [
                            'title' => 'Restrictions',
                            'icon' => '/images/icons/restrictions.png',
                            'items' => [
                                'This is an adventure activity requiring moderate fitness.',
                                'Recommended weight limit: 120 -130kg kg per person.',
                                'Limit is based on harness size and strap circumference. (Mens size 44 jean should fit)',
                                'If over 120 — 130 kg but fit your body shape may still allow safe harness fit.',
                                'Minimum age: 6 years old. Management reserves the right to decline a child which they think, for safety reasons should not do the Canopy Tour, regardless of age.',
                                'Anyone under the influence or suspected to be under the influence of alcohol are not allowed to participate in a Canopy Tour.',
                                'Pregnant or suspected pregnant women are not allowed to do a Canopy Tour.'
                            ]
                        ],
                        [
                            'title' => 'Tandems / Children',
                            'icon' => '/images/icons/family.png',
                            'items' => [
                                ''
                            ]
                        ],
                        [
                            'title' => 'Further Info',
                            'icon' => '/images/icons/info.png',
                            'items' => [
                                'Extra snacks and drinks available before and after your tour.',
                                'We accept card and cash payments on site.'
                            ]
                        ],
                        [
                            'title' => 'Cancellation / Refunds',
                            'icon' => '/images/icons/refund.png',
                            'items' => [
                                'NO REFUNDS WILL BE GIVEN FOR THE FOLLOWING REASONS:',
                                '- No-Shows',
                                '- Not completing the tour or deciding last minute not to zipline',
                                '- Any cancellations made within 24 hours of the tour',
                                '- Late arrivals',
                                '- Postponements within 24 hours of the tour'
                            ]
                        ],
                    ]
                ]);
            case 'Test Team':
                return array_merge($basePassData, [
                    'flightName' => $bookingItem->booking->team->name,
                    'location' => 'Cape Canopy Tour',
                    'address' => 'Address Placeholder',
                    'passenger' => $bookingItem->booking->lead_name,
                    'date' =>  $bookingItem->booking_inventory->date,
                    'time' => $bookingItem->booking_inventory->inventory_time_slot->start_time,
                    'seat' => $bookingItem->booking->reference,
                    'boarding_time' => $bookingItem->booking_inventory->inventory_time_slot->start_time,
                    'booking_no' => $bookingItem->booking->reference,
                    'flight' => $bookingItem->booking->team->name,
                    'passenger_name' => $bookingItem->booking->lead_name,
                    'sections' => [
                        [
                            'title' => 'Tour Includes',
                            'icon' => '/images/icons/tour.png',
                            'items' => [
                                'All equipment and training.',
                                'A return 4x4 experience from through the nature reserve.',
                                'A 4 — 5 hour fully guided mountain top zipline adventure along 13 elevated platforms.',
                                'Small exclusive groups of 8 — 9 people.',
                                '2x fully trained Cape Canopy Tour facilitators will join you on each tour.',
                                'A personalized video (this is available to purchase as an optional extra).'
                            ]
                        ],
                        [
                            'title' => 'Arrival',
                            'icon' => '/images/icons/location.png',
                            'items' => [
                                'Please arrive at least 10 — 15min BEFORE your tour time.',
                                'Allow sufficient travel time  —  the tour will start promptly and late guests cannot be accommodated.',
                                'If coming from Cape Town, please factor in an extra 30â€“45min for irregular traffic delays.',
                                'Once the safety briefing begins, late guests cannot join and the tour will be considered missed.'
                            ]
                        ],
                        [
                            'title' => 'What to Bring',
                            'icon' => '/images/icons/tshirt.png',
                            'items' => [
                                'Warm clothes — mountain weather is unpredictable.',
                                'Sunblock & Hat; rain jacket on rainy days.',
                                'A small light backpack (optional).',
                                'You may bring your phone or camera (at own risk).'
                            ]
                        ],
                        [
                            'title' => 'CBD Transfers',
                            'icon' => '/images/icons/car.png',
                            'items' => [
                                'If booked, be ready at your transfer departure time.',
                                'Transfers are operated by an external supplier.',
                                'Contact us if you have not been contacted by the transfer driver.'
                            ]
                        ],
                        [
                            'title' => 'Weather',
                            'icon' => '/images/icons/cloud.png',
                            'items' => [
                                'Tours are mildly weather-dependent but operate in most conditions.',
                                'The weather is monitored closely — tours may be cancelled, refunded, or rescheduled.',
                                'Weather changes quickly; contact the team if uncertain.',
                                'Notify the team 24 hours in advance if you want to move or cancel your tour.'
                            ]
                        ],
                        [
                            'title' => 'Restrictions',
                            'icon' => '/images/icons/restrictions.png',
                            'items' => [
                                'This is an adventure activity requiring moderate fitness.',
                                'Recommended weight limit: 100 — 110 kg per person.',
                                'Limit is based on harness size and strap circumference.',
                                'If over 100 — 110 kg but fit, your body shape may still allow safe harness fit.',
                                'Minimum age: 5 years old.'
                            ]
                        ],
                        [
                            'title' => 'Tandems / Children',
                            'icon' => '/images/icons/family.png',
                            'items' => [
                                'We can offer 2 tandems per tour.',
                                'Tandems for guests under 50 kg only.',
                                'Email: zipline@capecanopytour.co.za for children under 9 years.',
                                'Minimum age: 5 years old.',
                                'Children under 5 may need to ride tandem with a guide.'
                            ]
                        ],
                        [
                            'title' => 'Further Info',
                            'icon' => '/images/icons/info.png',
                            'items' => [
                                'Tips aren’t required but appreciated.',
                                'Extra snacks and drinks available before and after your tour.',
                                'Wi-Fi available at the base.',
                                'Bring a card — no cash accepted.'
                            ]
                        ],
                        [
                            'title' => 'Cancellation / Refunds',
                            'icon' => '/images/icons/refund.png',
                            'items' => [
                                '100% refund for cancellations 24+ hours before the tour.',
                                'No refund for late arrivals or missed tours.',
                                'If the company cancels, you receive a full refund.',
                                'Third-party refunds handled through the agent.'
                            ]
                        ],
                    ]
                ]);
            default:
                return $basePassData;
        }
    }

    protected function alertMissingBoardingPassTemplate(int $teamId, BookingItem $bookingItem): void
    {
        $typeAlert = TypeAlert::firstOrCreate(
            ['slug' => 'boarding_pass_template_missing'],
            ['name' => 'Boarding Pass Template Missing']
        );

        $alertText = sprintf(
            'Boarding pass template missing (team %d, booking %d, item %d).',
            $teamId,
            $bookingItem->booking_id ?? 0,
            $bookingItem->id ?? 0
        );

        $alreadyAlerted = Alert::where('team_id', $teamId)
            ->where('type_alert_id', $typeAlert->id)
            ->where('alert_text', $alertText)
            ->whereDate('created_at', now()->toDateString())
            ->exists();

        if ($alreadyAlerted) {
            return;
        }

        $alert = Alert::create([
            'alert_text' => $alertText,
            'alert_link' => route('admin.boardingpass.index', [], false),
            'type_alert_id' => $typeAlert->id,
            'team_id' => $teamId,
        ]);

        $users = User::where('team_id', $teamId)
            ->whereHas('roles', function ($query) {
                $query->whereIn('name', ['Manager', 'Consultant']);
            })
            ->with('roles')
            ->get();

        foreach ($users as $user) {
            $user->alerts()->attach($alert->id);
        }
    }

    protected function logPromoDiscountVisibility(?int $serviceId, string $context): void
    {
        if (!config('app.debug') || !$serviceId) {
            return;
        }

        $today = now()->toDateString();

        $promos = Promotion::select(
            'id',
            'name',
            'promo_code',
            'service_id',
            'internal_use_only',
            'booking_start_date',
            'booking_end_date'
        )->get();

        foreach ($promos as $promo) {
            $reasons = [];
            if (empty($promo->service_id)) {
                $reasons[] = 'missing_service_id';
            } elseif ((int) $promo->service_id !== (int) $serviceId) {
                $reasons[] = 'service_mismatch';
            }
            $bookingWindowStatus = 'unknown';
            if ($promo->booking_start_date && $promo->booking_end_date) {
                if ($promo->booking_start_date > $today) {
                    $bookingWindowStatus = 'upcoming';
                } elseif ($promo->booking_end_date < $today) {
                    $bookingWindowStatus = 'expired';
                } else {
                    $bookingWindowStatus = 'active';
                }
            }

            Log::info('Promo visibility debug', [
                'context' => $context,
                'service_id' => $serviceId,
                'promo_id' => $promo->id,
                'promo_code' => $promo->promo_code,
                'promo_name' => $promo->name,
                'promo_service_id' => $promo->service_id,
                'internal_use_only' => (bool) $promo->internal_use_only,
                'booking_window' => [
                    'start' => $promo->booking_start_date,
                    'end' => $promo->booking_end_date,
                ],
                'booking_window_status' => $bookingWindowStatus,
                'admin_status' => empty($reasons) ? 'included' : 'excluded',
                'admin_reasons' => $reasons,
            ]);
        }

        $discounts = Discount::with('services:id')
            ->select('id', 'name', 'applies_to')
            ->get();

        foreach ($discounts as $discount) {
            $serviceIds = $discount->services->pluck('id')->map(fn($id) => (int) $id)->all();
            $reasons = [];
            if (empty($serviceIds)) {
                $reasons[] = 'no_services';
            }
            if (!empty($serviceIds) && !in_array((int) $serviceId, $serviceIds, true)) {
                $reasons[] = 'service_mismatch';
            }

            Log::info('Discount visibility debug', [
                'context' => $context,
                'service_id' => $serviceId,
                'discount_id' => $discount->id,
                'discount_name' => $discount->name,
                'applies_to' => $discount->applies_to,
                'discount_service_ids' => $serviceIds,
                'status' => empty($reasons) ? 'included' : 'excluded',
                'reasons' => $reasons,
            ]);
        }
    }

    public function logCheckinAction(Request $request)
    {
        $validated = $request->validate([
            'booking_id' => 'required|integer',
            'booking_item_id' => 'required|integer',
            'customer_id' => 'nullable|integer',
            'action' => 'required|string',
        ]);

        $booking = Booking::find($validated['booking_id']);
        $bookingItem = BookingItem::find($validated['booking_item_id']);
        if (!$booking || !$bookingItem) {
            return response()->json(['success' => false], 404);
        }

        $this->logAudit('Check-in action', $booking, $bookingItem, [
            'action' => $validated['action'],
            'customer_id' => $validated['customer_id'] ?? null,
        ], false, true);

        return response()->json(['success' => true]);
    }

    public function editOld(Request $request, Booking $booking)
    {
        //abort_if(Gate::denies('booking_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $user = auth()->user();

        $booking->load([
            'booking_payments', // :id,booking_id,amount
        ])->get();

        $booking_items = BookingItem::with([
            'service',
            'season',
            'inventory',
            'customers', // :id,name,email,contact_number
            'customer_manifests.customer.booking_questionnaire', // :id,position,notes,is_indemnity,customer_id,booking_id\
            'booking_infos', // :id,booking_id,type_location_id,location,time,created_at,updated_at,deleted_at
            'customers.booking_questionnaire', // :id,booking_id,customer_id,guide_id,safety_guide_id,type_group_id,fullname,email,signature,birth_date,type_referral,country_id,province_id,is_medical,medical_detail,is_fit,is_agree
            'booking_detail', //:id,booking_id ,start_time,end_time
            'booking_fee', //:id,booking_id,tot_amount
            'booking_inventory', // :id,booking_id,inventory_id
            'booking_inventory.inventory_time_slot',
            'booking_staff', // :id,booking_id,user_id
            'booking_staff.user', // :id,name,email,contact_number
        ])->where('booking_id', $booking->id)->first();

        $users = User::select('name', 'id')->get();
        $today = now()->toDateString();
        $status_bookings = TypeBooking::select('name', 'id')->get();
        $wholesalers = Wholesaler::select('id', 'name')->where('team_id', auth()->user()->team_id)->get();
        //$services = Service::select('id', 'name')->get();
        $services = Service::select('id', 'name', 'allow_internal_capacity_override', 'duration', 'capacity')
            ->whereHas('seasons', function ($query) use ($today) {
                $query->whereDate('end_date', '>=', $today);
            })
            ->with([
                'seasons' => function ($query) use ($today) {
                    $query->select('id', 'name', 'start_date', 'end_date', 'service_id', 'rake_rate_adult', 'rake_rate_child', 'rake_rate_guide', 'allow_internal_price_override', 'status')
                        ->whereDate('end_date', '>=', $today);
                },
                'seasons.inventory',
                'seasons.inventory.inventory_time_slots',
            ])
            ->get();
        //$seasons = Season::select('id', 'name', 'service_id')->get();
        $seasons = Season::select('start_date', 'id')->get();
        // $inventories = Inventory::select('start_date', 'id')->get();
        $type_affiliates = TypeReferral::select('name', 'id')->get();
        $updated_bies = User::select('name', 'id')->get();
        $customers = Customer::select('full_name as name', 'id')->get();

        $viewMode = $request->input('view_mode', 'week');
        $startDate = Carbon::parse($request->input('start_date', now()));
        $timeslots = Booking::TIME_SLOTS;

        $schedule = [];
        $days = match ($viewMode) {
            'day' => 1,
            'week' => 7,
            'month' => 30,
            default => 7
        };
        $endDate = (clone $startDate)->addDays($days - 1);

        $vouchers = Voucher::select('id', 'voucher_code as name', 'amount', 'note', 'expire_date', 'season_id', 'service_id')->with('season', 'service')->get();
        $discounts = Discount::select('id', 'name', 'applies_to', 'percent_off')->with('services')->get();
        $wholesaler_rates = WholesalerRate::select('id', 'name', 'wholesaler_id', 'service_id', 'season_id', 'price_adult', 'price_child', 'price_guide', 'bill_back', 'is_prepaid_voucher', 'effective_from', 'effective_to', 'is_active', 'note')
            ->where('team_id', auth()->user()->team_id)
            ->whereHas('wholesaler')
            ->with('season', 'wholesaler')
            ->get();
        $promos = Promotion::select('id', 'name', 'promo_code', 'type', 'value', 'params', 'service_id', 'booking_start_date', 'booking_end_date', 'activity_start_date', 'activity_end_date')
            ->where('booking_start_date', '<=', $today)
            ->where('booking_end_date', '>=', $today)
            ->where('internal_use_only', false)
            ->with('service')
            ->get();
        $lookups = LookupItem::defaultsForTeam(auth()->user()->team_id);

        return Inertia::render('Admin/Bookings/Edit', [
            'wholesalers' => $wholesalers,
            'booking_items' => $booking_items,
            'booking' => $booking,
            'services' => $services,
            'inventories' => $seasons,
            'type_affiliates' => $type_affiliates,
            'updated_bies' => $updated_bies,
            'users' => $users,
            'status_bookings' => $status_bookings,
            'schedule' => $schedule,
            'start_date' => $startDate->toDateString(),
            'view_mode' => $viewMode,
            'days' => collect(CarbonPeriod::create($startDate, $endDate))
                ->map(fn(\Carbon\Carbon $d) => $d->format('D d'))
                ->values(),
            'adults' => 0,
            'children' => 0,
            'guides' => 0,
            'availableTimes' => [],
            'vouchers' => $vouchers,
            'discounts' => $discounts,
            'wholesaler_rates' => $wholesaler_rates,
            'promos' => $promos,
            'lookups' => $lookups,
        ]);




        // $users = User::pluck('name', 'id')->prepend(trans('global.pleaseSelect'), '');

        // $status_bookings = StatusBooking::pluck('name', 'id')->prepend(trans('global.pleaseSelect'), '');

        // $services = Service::pluck('name', 'id')->prepend(trans('global.pleaseSelect'), '');

        // $seasons = Season::pluck('name', 'id')->prepend(trans('global.pleaseSelect'), '');

        // $inventories = Inventory::pluck('start_date', 'id')->prepend(trans('global.pleaseSelect'), '');


        // $updated_bies = User::pluck('name', 'id')->prepend(trans('global.pleaseSelect'), '');

        // $customers = Customer::pluck('full_name as name', 'id');

        // $booking->load('user', 'status_booking', 'service', 'season', 'inventory', 'updated_by', 'customers', 'team');

        // return view('admin.bookings.edit', compact('booking', 'customers', 'inventories', 'seasons', 'services', 'status_bookings', 'updated_bies', 'users'));
    }

    private function createBookingNotes(Booking $booking, BookingItem $bookingItem, array $validated): void
    {
        $noteFields = [
            'invoice_note' => 'invoice_note',
            'email_reminder' => 'email_reminder',
            'booking_note' => 'booking_note',
        ];

        foreach ($noteFields as $field => $type) {
            $note = trim((string) ($validated[$field] ?? ''));
            if ($note === '') {
                continue;
            }
            $existing = BookingNote::where('booking_id', $booking->id)
                ->where('booking_item_id', $bookingItem->id)
                ->where('type', $type)
                ->orderByDesc('created_at')
                ->first();
            if ($existing && trim((string) $existing->note) === $note) {
                continue;
            }

            BookingNote::create([
                'booking_id' => $booking->id,
                'booking_item_id' => $bookingItem->id,
                'type' => $type,
                'note' => $note,
                'created_by_id' => auth()->id(),
            ]);
        }
    }

    public function addNote(Request $request)
    {
        $validated = $request->validate([
            'booking_id' => 'required|integer',
            'booking_item_id' => 'required|integer',
            'note' => 'required|string',
        ]);

        BookingNote::create([
            'booking_id' => $validated['booking_id'],
            'booking_item_id' => $validated['booking_item_id'],
            'type' => 'booking_note',
            'note' => trim($validated['note']),
            'created_by_id' => auth()->id(),
        ]);

        $booking = Booking::find($validated['booking_id']);
        $bookingItem = BookingItem::find($validated['booking_item_id']);
        if ($booking) {
            $this->logAudit('Booking note added', $booking, $bookingItem, [
                'note' => trim($validated['note']),
            ]);
        }

        return back()->with('success', 'Booking note added.');
    }
    public function updateOld(UpdateBookingRequest $request, Booking $booking)
    {
        //dd($request->all());
        //$booking->update($request->all());
        $locations = TypeLocation::pluck('id', 'name');
        $booking_infos = [];
        foreach ($locations as $key => $type_id) {
            $location = $request->input("{$key}_location");
            $time     = $request->input("{$key}_time");
            $meridiem = $request->input("{$key}_meridiem"); // Optional — only needed for pickup

            if ($location && $time) {
                // Adjust time to 24-hour if AM/PM is provided
                // if ($meridiem && in_array(strtoupper($meridiem), ['AM', 'PM'])) {
                //     $parsedTime = Carbon::createFromFormat('h:i A', "{$time} {$meridiem}");
                // } else {
                //     $parsedTime = Carbon::parse($time);
                // }

                $booking_infos[] = [
                    'booking_id'       => $booking->id,
                    'type_location_id' => $type_id,
                    'location'         => $location,
                    'time'             => $time, // ->format('H:i'),
                    'meridiem'         => $meridiem,
                ];
            }
        }
        //dd($booking_infos);
        foreach ($booking_infos as $info) {
            BookingInfo::updateOrCreate(
                [
                    'booking_id' => $info['booking_id'],
                    'type_location_id' => $info['type_location_id'],
                ],
                $info
            );
        }

        //$booking->customers()->sync($request->input('customers', []));

        return redirect()->route('admin.bookings.index');
    }


    public function updateLeadContact(Request $request, Booking $booking)
    {
        abort_if(Gate::denies('bookings_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $teamId = (int) auth()->user()->team_id;
        abort_if((int) $booking->team_id !== $teamId, Response::HTTP_FORBIDDEN, '403 Forbidden');

        $validated = $request->validate([
            'booking_item_id' => 'nullable|integer|exists:booking_items,id',
            'lead_mobile' => 'required|string|max:50',
        ]);

        $bookingItemQuery = BookingItem::with('customers')
            ->where('booking_id', $booking->id)
            ->where('team_id', $teamId);

        if (!empty($validated['booking_item_id'])) {
            $bookingItemQuery->where('id', $validated['booking_item_id']);
        }

        $bookingItem = $bookingItemQuery->orderBy('id')->first();
        $leadCustomer = $bookingItem?->customers?->firstWhere('pivot.is_lead', 1)
            ?? ($booking->customer_id ? Customer::find($booking->customer_id) : null);

        if (!$leadCustomer) {
            throw ValidationException::withMessages([
                'lead_mobile' => 'No lead customer is linked to this booking.',
            ]);
        }

        $leadCustomer->update([
            'contact_number' => $validated['lead_mobile'],
        ]);

        return back()->with('success', 'Lead mobile updated.');
    }


    public function add(Request $request, Booking $booking)
    {
        //abort_if(Gate::denies('booking_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $user = auth()->user();

        // $booking->load([
        //     'booking_items',
        //     'booking_items.service',
        //     'booking_items.season',
        //     'booking_items.inventory',
        //     'booking_items.customers',
        //     'booking_items.customer_manifests.customer.booking_questionnaire',
        //     'booking_items.booking_infos',
        //     'booking_items.customers.booking_questionnaire',
        //     'booking_items.booking_detail',
        //     'booking_items.booking_fee',
        //     'booking_payments',
        //     'booking_items.booking_inventory',
        //     'booking_items.booking_staff',
        //     'booking_items.booking_staff.user',
        // ]);

        // $item = $booking->booking_items->get(0);
        $booking->load([
            'booking_payments',
            'files',
        ]);

        $requestedBookingItemId = $request->integer('booking_item_id');
        $bookingItemQuery = BookingItem::withTrashed()->with([
            'service',
            'season',
            'booking' => fn ($query) => $query->withTrashed(),
            'inventory',
            'customers.nationality:id,name,nationality',
            'customer_manifests' => fn ($query) => $query->withTrashed(),
            'customer_manifests.customer.booking_questionnaire',
            'booking_infos' => fn ($query) => $query->withTrashed(),
            'customers.booking_questionnaire',
            'booking_detail' => fn ($query) => $query->withTrashed(),
            'booking_fee' => fn ($query) => $query->withTrashed(),
            'price_lines' => fn ($query) => $query->withTrashed(),
            'booking_inventory' => fn ($query) => $query->withTrashed(),
            'booking_inventory.inventory_time_slot' => fn ($query) => $query->withTrashed(),
            'booking_staff' => fn ($query) => $query->withTrashed(),
            'booking_staff.user',
        ])
            ->where('booking_id', $booking->id);

        if ($requestedBookingItemId) {
            $bookingItemQuery->where('id', $requestedBookingItemId);
        }

        $bookingItem = $bookingItemQuery->orderBy('id')->firstOrFail();

        $bookingNotes = BookingNote::with('creator:id,name')
            ->where('booking_id', $booking->id)
            ->when($bookingItem?->id, function ($query, $bookingItemId) {
                $query->where('booking_item_id', $bookingItemId);
            })
            ->where('type', 'booking_note')
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($note) {
                return [
                    'id' => $note->id,
                    'note' => $note->note,
                    'created_at' => $note->created_at?->format('Y-m-d H:i:s'),
                    'created_by' => $note->creator?->name,
                ];
            });

        $manifest = $bookingItem->paxByBookingItem($bookingItem->id);
        if ($bookingItem) {
            $formatIndemnityDocument = function (?CustomerIndemnityDocument $document) {
                if (!$document) {
                    return null;
                }

                $path = ltrim((string) $document->signed_pdf_path, '/');
                $url = str_starts_with($path, 'http://') || str_starts_with($path, 'https://')
                    ? $path
                    : asset(str_starts_with($path, 'storage/') ? $path : 'storage/' . $path);

                return [
                    'id' => $document->id,
                    'uuid' => $document->uuid,
                    'file_name' => 'indemnity-' . ($document->booking?->reference ?: $document->uuid) . '.pdf',
                    'url' => $url,
                    'signed_at' => $document->signed_at?->format('Y-m-d H:i:s'),
                    'emailed_at' => $document->emailed_at?->format('Y-m-d H:i:s'),
                ];
            };

            $indemnityDocumentsByCustomer = CustomerIndemnityDocument::with('booking:id,reference')
                ->where('booking_item_id', $bookingItem->id)
                ->whereNotNull('customer_id')
                ->orderByDesc('signed_at')
                ->orderByDesc('id')
                ->get()
                ->unique('customer_id')
                ->keyBy('customer_id');

            $confirmOptions = TypeConfirmation::whereIn('id', [1, 2])
                ->select('id', 'name')
                ->get()
                ->map(fn($row) => ['id' => $row->id, 'name' => $row->name])
                ->values()
                ->all();

            $monthNames = [
                'January',
                'February',
                'March',
                'April',
                'May',
                'June',
                'July',
                'August',
                'September',
                'October',
                'November',
                'December',
            ];

            $optionMaps = [
                'type_group_id' => TypeGroup::select('id', 'name')
                    ->get()
                    ->map(fn($row) => ['id' => $row->id, 'name' => $row->name])
                    ->values()
                    ->all(),
                'referral_id' => TypeReferral::select('id', 'name')
                    ->get()
                    ->map(fn($row) => ['id' => $row->id, 'name' => $row->name])
                    ->values()
                    ->all(),
                'continent_id' => Continent::select('id', 'name')
                    ->get()
                    ->map(fn($row) => ['id' => $row->id, 'name' => $row->name])
                    ->values()
                    ->all(),
                'country_id' => Country::select('id', 'name')
                    ->get()
                    ->map(fn($row) => ['id' => $row->id, 'name' => $row->name])
                    ->values()
                    ->all(),
                'province_id' => State::select('id', 'name')
                    ->get()
                    ->map(fn($row) => ['id' => $row->id, 'name' => $row->name])
                    ->values()
                    ->all(),
                'age_id' => Questionnaire::AGES,
                'gender' => Questionnaire::GENDERS,
                'medical_id' => $confirmOptions,
                'is_fit' => $confirmOptions,
                'is_agree' => $confirmOptions,
                'marketing_opt_in' => $confirmOptions,
                'pregnant' => $confirmOptions,
                'birthday_month' => collect($monthNames)
                    ->map(fn($name, $index) => ['id' => $index + 1, 'name' => $name])
                    ->values()
                    ->all(),
                'birthday_day' => collect(range(1, 31))
                    ->map(fn($day) => ['id' => $day, 'name' => (string) $day])
                    ->values()
                    ->all(),
                'parent_id' => $bookingItem->customers
                    ->map(fn($customer) => ['id' => $customer->id, 'name' => $customer->full_name])
                    ->values()
                    ->all(),
            ];
            $customOptionMaps = QuestionSite::with('question:id,slug,is_custom')
                ->where('service_id', $bookingItem->service_id)
                ->where('season_id', $bookingItem->season_id)
                ->get()
                ->filter(fn($site) => $site->question?->is_custom)
                ->mapWithKeys(function ($site) {
                    $options = $site->custom_options ?? [];
                    return [$site->question->slug => is_array($options) ? $options : []];
                })
                ->all();
            if (!empty($customOptionMaps)) {
                $optionMaps = array_merge($optionMaps, $customOptionMaps);
            }

            $resolveAnswer = function ($value, $slug) use ($optionMaps) {
                if ($value === null || $value === '') {
                    return null;
                }

                $options = $optionMaps[$slug] ?? null;
                if (!$options || !is_array($options) || count($options) === 0) {
                    return $value;
                }

                $decodedValue = $value;
                if (is_string($value)) {
                    $trimmed = trim($value);
                    if (
                        ($trimmed !== '') &&
                        ((str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) ||
                            (str_starts_with($trimmed, '{') && str_ends_with($trimmed, '}')))
                    ) {
                        $decoded = json_decode($trimmed, true);
                        if (json_last_error() === JSON_ERROR_NONE) {
                            $decodedValue = $decoded;
                        }
                    }
                }

                $mapOption = function ($raw) use ($options) {
                    foreach ($options as $option) {
                        $optionId = $option['id'] ?? $option['value'] ?? $option['slug'] ?? null;
                        if ($optionId !== null && (string) $optionId === (string) $raw) {
                            return $option['name'] ?? $option['label'] ?? $option['title'] ?? $raw;
                        }
                    }
                    return $raw;
                };

                if (is_array($decodedValue)) {
                    return collect($decodedValue)
                        ->map(fn($val) => $mapOption($val))
                        ->implode(', ');
                }

                return $mapOption($decodedValue);
            };

            $answersByCustomer = QuestionAnswer::with([
                'question.question_sites' => function ($query) use ($bookingItem) {
                    $query->where('service_id', $bookingItem->service_id)
                        ->where('season_id', $bookingItem->season_id);
                },
            ])
                ->where('booking_item_id', $bookingItem->id)
                ->get()
                ->groupBy('customer_id');

            $formatAnswers = function ($answers) use ($resolveAnswer, $optionMaps, $bookingItem) {
                return collect($answers)
                    ->map(function ($answer) use ($resolveAnswer, $optionMaps, $bookingItem) {
                        $seasonId = $bookingItem?->season_id;
                        $site = $seasonId
                            ? $answer->question?->question_sites?->firstWhere('season_id', $seasonId)
                            : null;
                        $slug = $answer->question?->slug;
                        $mappedOptions = $slug ? ($optionMaps[$slug] ?? null) : null;

                        return [
                            'id' => $answer->id,
                            'answer' => $answer->answer,
                            'resolved_answer' => $slug ? $resolveAnswer($answer->answer, $slug) : $answer->answer,
                            'question' => [
                                'id' => $answer->question?->id,
                                'name' => $answer->question?->name,
                                'slug' => $answer->question?->slug,
                                'type' => $answer->question?->type,
                                'options' => $mappedOptions ?? $answer->question?->options,
                            ],
                            'sort_order' => $site?->sort_order ?? 999,
                        ];
                    })
                    ->sortBy('sort_order')
                    ->values();
            };

            // Attach resolved question answers to BOTH the raw manifests and the computed manifest rows.
            $bookingItem->customer_manifests?->each(function ($customerManifest) use ($answersByCustomer, $formatAnswers, $indemnityDocumentsByCustomer, $formatIndemnityDocument) {
                $answers = $formatAnswers($answersByCustomer->get($customerManifest->customer_id, collect()));
                $customerManifest->setAttribute('question_answers', $answers);
                $customerManifest->setAttribute('signed_indemnity_document', $formatIndemnityDocument($indemnityDocumentsByCustomer->get($customerManifest->customer_id)));
            });

            $manifest = collect($manifest)
                ->map(function ($row) use ($answersByCustomer, $formatAnswers, $indemnityDocumentsByCustomer, $formatIndemnityDocument) {
                    $customerId = $row['customer_id'] ?? null;
                    $row['question_answers'] = $customerId
                        ? $formatAnswers($answersByCustomer->get($customerId, collect()))
                        : collect();
                    $row['signed_indemnity_document'] = $customerId
                        ? $formatIndemnityDocument($indemnityDocumentsByCustomer->get($customerId))
                        : null;
                    return $row;
                })
                ->values();
        }
        //dd($manifest);
        $staff = User::with('roles:id,name')
            ->whereHas('roles', function ($query) {
                $query->whereIn('id', [4, 5, 6]);
            })
            ->when($user->team_id, function ($query, $teamId) {
                $query->where('team_id', $teamId);
            })
            ->select('name', 'id')
            ->get()
            ->map(function ($user) {
                $roleName = $user->roles->first()?->name ?? 'No Role';
                return collect([
                    'id'   => $user->id,
                    'name' => $user->name,
                    'role' => $roleName,
                ]);
            });
        // ->flatMap(function ($user) {
        //     return $user->roles->map(function ($role) use ($user) {
        //         return "{$user->name} - {$role->name}";
        //     });
        // });
        //dd($booking);
        $lookups = LookupItem::defaultsForTeam(auth()->user()->team_id);
        $invoiceIds = Invoice::where('booking_id', $booking->id)->pluck('id')->all();
        $bookingEmails = Email::where(function ($query) use ($booking, $invoiceIds) {
            $query->where(function ($sub) use ($booking) {
                $sub->where('auditable_type', 'App\Models\Booking')
                    ->where('auditable_id', $booking->id);
            });
            if (!empty($invoiceIds)) {
                $query->orWhere(function ($sub) use ($invoiceIds) {
                    $sub->where('auditable_type', 'App\Models\Invoice')
                        ->whereIn('auditable_id', $invoiceIds);
                });
            }
        })
            ->orderByDesc('sent_at')
            ->get()
            ->map(function ($email) {
                $sentAt = $email->sent_at;
                if (is_string($sentAt)) {
                    try {
                        $sentAt = Carbon::parse($sentAt);
                    } catch (\Throwable $e) {
                        $sentAt = null;
                    }
                }
                $attachmentUrl = $email->attachment_path
                    ? Storage::disk('public')->url($email->attachment_path)
                    : null;
                return [
                    'id' => $email->id,
                    'sender' => $email->sender,
                    'receiver' => $email->receiver,
                    'subject' => $email->subject,
                    'auditable_type' => $email->auditable_type,
                    'sent_at' => $sentAt?->format('Y-m-d H:i:s'),
                    'attachment_path' => $attachmentUrl,
                ];
            });

        // Audit logs can grow quickly; fetch a bounded set and avoid N+1 user lookups.
        $auditLogMax = 200;
        $auditLogFetchLimit = $auditLogMax * 3; // allow some headroom for dedupe

        $auditLogsQuery = AuditLog::query()
            ->select([
                'id',
                'description',
                'subject_id',
                'subject_type',
                'user_id',
                'properties',
                'host',
                'created_at',
            ])
            ->where(function ($query) use ($booking, $bookingItem) {
                $query->where(function ($sub) use ($booking) {
                    $sub->where('subject_type', 'App\Models\Booking')
                        ->where('subject_id', $booking->id);
                });
                if ($bookingItem?->id) {
                    $query->orWhere(function ($sub) use ($bookingItem) {
                        $sub->where('subject_type', 'App\Models\BookingItem')
                            ->where('subject_id', $bookingItem->id);
                    });
                }
            })
            ->orderByDesc('created_at')
            ->limit($auditLogFetchLimit);

        $rawAuditLogs = $auditLogsQuery->get();
        $auditLogKey = function ($log) {
            $createdAt = $log->created_at?->format('Y-m-d H:i:s') ?? (string) $log->created_at;
            $properties = (string) $log->properties;
            return implode('|', [
                $log->description,
                $createdAt,
                (string) $log->user_id,
                (string) $log->host,
                $properties,
            ]);
        };
        $seenAuditKeys = [];
        $dedupedAuditLogs = collect();
        foreach ($rawAuditLogs->where('subject_type', Booking::class) as $log) {
            $key = $auditLogKey($log);
            if (!isset($seenAuditKeys[$key])) {
                $seenAuditKeys[$key] = true;
                $dedupedAuditLogs->push($log);
            }
        }
        foreach ($rawAuditLogs->where('subject_type', BookingItem::class) as $log) {
            $key = $auditLogKey($log);
            if (!isset($seenAuditKeys[$key])) {
                $seenAuditKeys[$key] = true;
                $dedupedAuditLogs->push($log);
            }
        }

        $dedupedAuditLogs = $dedupedAuditLogs
            ->sortByDesc('created_at')
            ->values()
            ->take($auditLogMax);

        $userNames = User::whereIn('id', $dedupedAuditLogs->pluck('user_id')->filter()->unique()->values())
            ->pluck('name', 'id');

        $auditLogs = $dedupedAuditLogs
            ->map(function ($log) use ($userNames) {
                $userName = $log->user_id ? ($userNames->get($log->user_id) ?? null) : null;
                return [
                    'id' => $log->id,
                    'description' => $log->description,
                    'subject_type' => $log->subject_type,
                    'subject_id' => $log->subject_id,
                    'user' => $userName,
                    'host' => $log->host,
                    'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
                ];
            });

        $settings = LookupItem::settingsForTeam($user->team_id);

        return Inertia::render('Admin/Bookings/Add', [
            'paymentWindow' => $bookingItem->trashed() ? null : ($this->paymentWindows([$booking], (int) $user->team_id)[$booking->id] ?? null),
            'booking' => $booking,
            'manifest' => $manifest,
            'bookingItem' => $bookingItem,
            'staff' => $staff,
            'lookups' => $lookups,
            'settings' => $settings,
            'bookingNotes' => $bookingNotes,
            'bookingEmails' => $bookingEmails,
            'bookingAuditLogs' => $auditLogs,
            'boardingPassRegenerateButtonEnabled' => config('browsershot.admin_booking_boarding_pass_regenerate_button_enabled', false),
        ]);
    }

    public function show(Booking $booking)
    {
        abort_if(Gate::denies('booking_show'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $booking->load('user', 'status_booking', 'service', 'season', 'inventory', 'updated_by', 'customers', 'team');

        return view('admin.bookings.show', compact('booking'));
    }

    public function destroy(Booking $booking)
    {
        // abort_if(Gate::denies('booking_delete'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $this->logAudit('Booking cancelled', $booking, $booking->booking_items->first(), [
            'reason' => 'manual',
        ]);
        $booking_items = $booking->booking_items;
        foreach ($booking_items as $item) {
            $item->delete();
        }

        $booking->delete();

        return back();
    }

    public function reinstate(Request $request, $booking)
    {
        $forceCapacityOverride = $request->boolean('force_capacity_override');
        $booking = Booking::withTrashed()->findOrFail($booking);

        if ((int) $booking->team_id !== (int) auth()->user()->team_id) {
            abort(Response::HTTP_FORBIDDEN, '403 Forbidden');
        }

        $items = BookingItem::withTrashed()
            ->with([
                'service',
                'booking_inventory' => fn($query) => $query->withTrashed(),
            ])
            ->where('booking_id', $booking->id)
            ->where('team_id', auth()->user()->team_id)
            ->get();

        if ($items->isEmpty()) {
            return back()->with('error', 'No booking items found to reinstate.');
        }

        foreach ($items as $item) {
            $inventory = $item->booking_inventory;

            if (!$inventory || !$inventory->inventory_time_slot_id || !$inventory->getRawOriginal('date')) {
                return back()->with('error', 'This booking cannot be reinstated because its original slot details are missing.');
            }

            try {
                $this->validateSlotCapacity(
                    $item->service,
                    $inventory->getRawOriginal('date'),
                    (int) $inventory->inventory_time_slot_id,
                    (int) $inventory->pax,
                    (int) auth()->user()->team_id,
                    $item->trashed() ? null : $item->id
                );
            } catch (ValidationException $e) {
                if (!$forceCapacityOverride) {
                    return back()->with('error', collect($e->errors())->flatten()->first() ?: 'This booking cannot be reinstated because the slot is full.');
                }
            }
        }

        DB::transaction(function () use ($booking, $items, $forceCapacityOverride) {
            if ($booking->trashed()) {
                $booking->restore();
            }

            foreach ($items as $item) {
                if ($item->trashed()) {
                    $item->restore();
                }

                BookingInventory::withTrashed()
                    ->where('booking_item_id', $item->id)
                    ->restore();
                BookingFee::withTrashed()
                    ->where('booking_item_id', $item->id)
                    ->restore();
                BookingDetail::withTrashed()
                    ->where('booking_item_id', $item->id)
                    ->restore();
            }

            $this->logAudit('Booking reinstated', $booking, $items->first(), [
                'reason' => 'manual',
                'force_capacity_override' => $forceCapacityOverride,
            ]);
        });

        return back()->with('success', 'Booking reinstated.');
    }

    public function holdForEft($booking)
    {
        abort_if(Gate::denies('bookings_edit'), Response::HTTP_FORBIDDEN);
        $teamId = (int) auth()->user()->team_id;

        return DB::transaction(function () use ($booking, $teamId) {
            // Expiry locks and rechecks this same row before releasing capacity.
            $record = Booking::whereKey($booking)->where('team_id', $teamId)->lockForUpdate()->firstOrFail();
            $record->load('booking_payments');
            $window = $this->paymentWindows([$record], $teamId)[$record->id] ?? null;
            if (! $window || $window['staff_managed'] || ! $record->booking_items()->where('team_id', $teamId)->exists()) {
                return back()->with('error', 'This booking is no longer eligible for an EFT hold. Check its payment or expiry status.');
            }

            // Reuse Restore's staff-management marker without recording a payment.
            $record->update(['payment_window_restored_at' => now(), 'updated_by_id' => auth()->id()]);
            $this->logAudit('Booking held for EFT by staff', $record, null, [
                'previous_deadline' => $window['expires_at'],
                'payment_window_restored_at' => $record->payment_window_restored_at->toIso8601String(),
            ]);

            return back()->with('success', 'Booking held for EFT. Automatic expiry stopped. Payment is still outstanding.');
        }, 3);
    }

    public function restoreExpired($booking)
    {
        abort_if(Gate::denies('bookings_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $teamId = (int) auth()->user()->team_id;
        $userId = (int) auth()->id();

        try {
            DB::transaction(function () use ($booking, $teamId, $userId) {
                $booking = Booking::query()
                    ->whereKey($booking)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_if((int) $booking->team_id !== $teamId, Response::HTTP_FORBIDDEN, '403 Forbidden');

                if ($booking->payment_window_expired_at === null || (int) $booking->status_payment_id === 2) {
                    throw ValidationException::withMessages([
                        'booking' => 'This booking is not an expired unpaid booking.',
                    ]);
                }

                if ($booking->session_id === null || $booking->user_id !== null) {
                    throw ValidationException::withMessages([
                        'booking' => 'Only expired public provisional bookings can be restored with this action.',
                    ]);
                }

                if ((float) $booking->tot_paid > 0
                    || $booking->booking_payments()->where('status_payment_id', 2)->exists()) {
                    throw ValidationException::withMessages([
                        'booking' => 'This booking has payment activity and must be reviewed before restoration.',
                    ]);
                }

                $items = BookingItem::query()
                    ->with(['service', 'booking_inventory'])
                    ->where('booking_id', $booking->id)
                    ->where('team_id', $teamId)
                    ->get();

                if ($items->isEmpty()) {
                    throw ValidationException::withMessages([
                        'booking' => 'No booking activities were found to restore.',
                    ]);
                }

                $slotIds = $items
                    ->pluck('booking_inventory.inventory_time_slot_id')
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values();

                InventoryTimeSlot::query()
                    ->whereIn('id', $slotIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($items as $item) {
                    $inventory = $item->booking_inventory;
                    $bookingDate = $inventory?->getRawOriginal('date');

                    if (! $item->service || ! $inventory || ! $inventory->inventory_time_slot_id || ! $bookingDate) {
                        throw ValidationException::withMessages([
                            'booking' => 'This booking cannot be restored because its original activity or slot details are missing.',
                        ]);
                    }

                    $this->validateSlotCapacity(
                        $item->service,
                        $bookingDate,
                        (int) $inventory->inventory_time_slot_id,
                        (int) $inventory->pax,
                        $teamId,
                        $item->id
                    );
                }

                $expiredAt = $booking->payment_window_expired_at->copy();
                $restoredAt = now();

                $booking->update([
                    'payment_window_expired_at' => null,
                    'payment_window_restored_at' => $restoredAt,
                    'updated_by_id' => $userId,
                ]);

                $this->logAudit('Expired booking restored by staff', $booking, $items->first(), [
                    'previous_payment_window_expired_at' => $expiredAt->format('Y-m-d H:i:s'),
                    'payment_window_restored_at' => $restoredAt->format('Y-m-d H:i:s'),
                    'restored_as_staff_managed' => true,
                ]);
            }, 3);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->first()
                ?: 'This expired booking could not be restored.');
        }

        return back()->with('success', 'Expired booking restored and moved to staff management.');
    }

    public function cancelSlot(Request $request)
    {
        $validated = $request->validate([
            'booking_date' => 'required|date',
            'inventory_time_slot_id' => 'required|integer',
            'service_id' => 'required|integer',
        ]);

        $items = BookingItem::with('booking')
            ->where('team_id', auth()->user()->team_id)
            ->where('service_id', $validated['service_id'])
            ->whereHas('booking_inventory', function ($query) use ($validated) {
                $query->whereDate('date', $validated['booking_date'])
                    ->where('inventory_time_slot_id', $validated['inventory_time_slot_id']);
            })
            ->get();

        if ($items->isEmpty()) {
            return back()->with('error', 'No bookings found for that slot.');
        }

        $bookingIds = $items->pluck('booking_id')->unique()->values();

        $bookingsForAudit = Booking::whereIn('id', $bookingIds)->get()->keyBy('id');
        foreach ($items as $item) {
            $booking = $bookingsForAudit->get($item->booking_id);
            if ($booking) {
                $this->logAudit('Booking cancelled (slot)', $booking, $item, [
                    'booking_date' => $validated['booking_date'],
                    'inventory_time_slot_id' => $validated['inventory_time_slot_id'],
                    'service_id' => $validated['service_id'],
                ]);
            }
        }

        DB::transaction(function () use ($items, $bookingIds) {
            foreach ($items as $item) {
                $item->delete();
            }

            $bookings = Booking::whereIn('id', $bookingIds)->get();
            foreach ($bookings as $booking) {
                if ($booking->booking_items()->count() === 0) {
                    $booking->delete();
                }
            }
        });

        return back()->with('success', 'Bookings cancelled for that slot.');
    }

    public function updateTimeslot(Request $request)
    {
        $validated = $request->validate([
            'booking_id' => 'required|exists:bookings,id',
            'booking_item_id' => 'nullable|exists:booking_items,id',
            'booking_date' => 'required|date',
            'start_time' => 'required|integer',
        ]);

        DB::transaction(function () use ($validated) {
            $booking = Booking::where('id', $validated['booking_id'])
                ->where('team_id', auth()->user()->team_id)
                ->firstOrFail();

            $bookingItemQuery = BookingItem::with(['service', 'booking_inventory', 'booking_detail'])
                ->where('booking_id', $booking->id)
                ->where('team_id', auth()->user()->team_id);

            if (!empty($validated['booking_item_id'])) {
                $bookingItemQuery->where('id', $validated['booking_item_id']);
            }

            $bookingItem = $bookingItemQuery->orderBy('id')->firstOrFail();
            $inventory = Inventory::where('season_id', $bookingItem->season_id)->first();

            if (!$inventory) {
                throw ValidationException::withMessages([
                    'booking_date' => 'This season has no inventory.',
                ]);
            }

            $inventoryTimeSlot = InventoryTimeSlot::where('inventory_id', $inventory->id)
                ->where('id', $validated['start_time'])
                ->first();

            if (!$inventoryTimeSlot) {
                throw ValidationException::withMessages([
                    'start_time' => 'Selected time slot does not exist for this inventory.',
                ]);
            }

            $inventoryTypeDayId = $this->resolveInventoryTypeDayId($inventory, $validated['booking_date']);
            $requestedPax = (int) ($bookingItem->booking_inventory?->pax ?? ($bookingItem->pax_adults + $bookingItem->pax_children));
            $sameOrReducedSlot = $this->isSameOrReducedBookingSlot(
                $bookingItem,
                $validated['booking_date'],
                $inventoryTimeSlot->id,
                $requestedPax,
                (int) $bookingItem->service_id
            );

            if (!$sameOrReducedSlot) {
                $this->validateSlotCapacity(
                    $bookingItem->service,
                    $validated['booking_date'],
                    $inventoryTimeSlot->id,
                    $requestedPax,
                    auth()->user()->team_id,
                    $bookingItem->id
                );
            }

            $bookingDetail = $bookingItem->booking_detail;
            if (!$bookingDetail) {
                $bookingDetail = BookingDetail::create([
                    'booking_item_id' => $bookingItem->id,
                    'team_id' => auth()->user()->team_id,
                ]);
            }

            BookingInventory::updateOrCreate(
                ['booking_item_id' => $bookingItem->id],
                [
                    'booking_detail_id' => $bookingDetail->id,
                    'adults' => (int) $bookingItem->pax_adults,
                    'children' => (int) $bookingItem->pax_children,
                    'guides' => (int) $bookingItem->pax_guides,
                    'pax' => $requestedPax,
                    'date' => $validated['booking_date'],
                    'inventory_type_day_id' => $inventoryTypeDayId,
                    'inventory_time_slot_id' => $inventoryTimeSlot->id,
                    'team_id' => auth()->user()->team_id,
                ]
            );

            if ($bookingItem->booking_inventory?->inventory_override_id) {
                InventoryOverride::where('id', $bookingItem->booking_inventory->inventory_override_id)
                    ->where('team_id', auth()->user()->team_id)
                    ->update([
                        'date' => $validated['booking_date'],
                        'time' => $inventoryTimeSlot->start_time,
                        'updated_by_id' => auth()->id(),
                    ]);
            }

            $booking->update([
                'due_date' => $validated['booking_date'],
            ]);

            $this->logAudit('Booking timeslot updated', $booking, $bookingItem, [
                'booking_date' => $validated['booking_date'],
                'inventory_time_slot_id' => $inventoryTimeSlot->id,
                'start_time' => $inventoryTimeSlot->start_time,
            ]);
        });

        return back()->with('success', 'Booking time slot updated.');
    }

    public function sendEmail(Request $request)
    {
        $validated = $request->validate([
            'booking_id' => 'required|exists:bookings,id',
            'booking_item_id' => 'nullable|exists:booking_items,id',
            'customer_id' => 'required|exists:customers,id',
            'recipient' => 'required|email',
            'subject' => 'required',
            'content' => 'required',
            'include_invoice_link' => 'nullable|boolean',
            'include_checkin_link' => 'nullable|boolean',
            'include_payment_link' => 'nullable|boolean',
            'include_invoice_pdf' => 'nullable|boolean',
            'include_boarding_pass_pdf' => 'nullable|boolean',
        ]);

        $booking = Booking::with(['booking_items.booking_inventory.inventory_time_slot'])->findOrFail($request->input('booking_id'));
        $customer = Customer::findOrFail($request->input('customer_id'));
        $recipient = $validated['recipient'];
        $subject = $validated['subject'];
        $content = $validated['content'];
        $links = [];
        $attachments = [];

        if (!empty($validated['include_invoice_link'])) {
            $links[] = [
                'label' => 'View Invoice',
                'url' => URL::signedRoute(
                    'front.invoices.signed',
                    ['booking' => $booking->id]
                ),
            ];
        }

        if (!empty($validated['include_checkin_link'])) {
            $bookingItem = $booking->booking_items
                ->firstWhere('id', (int) ($validated['booking_item_id'] ?? 0))
                ?? $booking->booking_items->first();

            if (!$bookingItem) {
                throw ValidationException::withMessages([
                    'include_checkin_link' => 'A check-in link could not be generated because this booking has no activity item.',
                ]);
            }

            $links[] = [
                'label' => 'Complete Check-in',
                'url' => $this->signedCheckinLink($booking, $bookingItem, $customer),
            ];
        }

        if (!empty($validated['include_payment_link'])) {
            $links[] = [
                'label' => 'Make Payment',
                'url' => URL::signedRoute(
                    'front.payment.booking.signed',
                    ['booking' => $booking->id]
                ),
            ];
        }

        if (!empty($validated['include_invoice_pdf'])) {
            $invoicePath = $this->latestInvoicePdfPath($booking);
            if (!$invoicePath) {
                throw ValidationException::withMessages([
                    'include_invoice_pdf' => 'An invoice PDF could not be found. Please regenerate or resend the invoice first.',
                ]);
            }
            $attachments[] = $invoicePath;
        }

        if (!empty($validated['include_boarding_pass_pdf'])) {
            $bookingItem = $booking->booking_items
                ->firstWhere('id', (int) ($validated['booking_item_id'] ?? 0))
                ?? $booking->booking_items->first();

            $boardingPassPath = $bookingItem ? $this->latestBoardingPassPdfPath($bookingItem) : null;
            if (!$boardingPassPath) {
                throw ValidationException::withMessages([
                    'include_boarding_pass_pdf' => 'A boarding pass PDF could not be found for this activity.',
                ]);
            }
            $attachments[] = $boardingPassPath;
        }

        if (!empty($links)) {
            $content .= '<hr><p><strong>Useful links</strong></p><ul>';
            foreach ($links as $link) {
                $content .= '<li><a href="' . e($link['url']) . '">' . e($link['label']) . '</a></li>';
            }
            $content .= '</ul>';
        }
        $emailDispatch = app(EmailDispatchService::class);
        if (!$emailDispatch->canSendManual($booking->team_id)) {
            return redirect()->back()->with('error', $emailDispatch->manualDisabledMessage());
        }
        // $subject = 'New Booking';
        // $content = '<p>Hello,</p><p>A new booking has been created for you.</p><p>Please login to your account to view the booking.</p>';
        Email::create([
            'sender'         => config('mail.from.address'),
            'receiver'       => $recipient,
            'subject'        => $subject,
            'body'           => strip_tags($content), // or a summary
            'attachment_path' => null,
            'sent'           => true,
            'sent_at'        => now(),
            'user_id'        => auth()->user()->id,
            'auditable_type' => 'App\Models\Booking',
            'auditable_id'   => $booking->id,
            'team_id'        => auth()->user()->team_id,
        ]);
        $this->logAudit('Email sent (manual)', $booking, null, [
            'subject' => $subject,
            'receiver' => $recipient,
            'links' => array_column($links, 'label'),
            'attachments' => array_map('basename', $attachments),
        ]);

        Mail::to($recipient)->send(new MessageGuestMail($subject, $content, $attachments));

        return redirect()->back()->with('success', 'Message sent');
    }

    public function regenerateBoardingPass(Request $request, Booking $booking)
    {
        abort_if(Gate::denies('bookings_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $this->assertBookingBelongsToTeam($booking);

        $validated = $request->validate([
            'booking_item_id' => ['required', 'integer', 'exists:booking_items,id'],
        ]);

        $bookingItem = BookingItem::with([
            'booking.team.file_logo',
            'service',
            'customers',
            'booking_inventory.inventory_time_slot',
            'booking_inventory.inventory_type_day.type_day',
            'booking_fee',
        ])
            ->whereKey($validated['booking_item_id'])
            ->where('booking_id', $booking->id)
            ->where('team_id', auth()->user()->team_id)
            ->firstOrFail();

        $dir = "pass/{$bookingItem->id}";
        $path = "{$dir}/boarding_pass_{$bookingItem->id}.pdf";
        $temporaryPath = "{$dir}/.boarding_pass_{$bookingItem->id}_" . Str::uuid() . '.pdf';
        $disk = Storage::disk('public');

        try {
            $passData = $this->getPassDetails($bookingItem);
            $html = view('pdfs.boarding-pass', ['data' => $passData])->render();
            $disk->makeDirectory($dir);

            $shot = Browsershot::html($html);
            $chromePath = config('browsershot.chrome_path');
            if (!empty($chromePath)) {
                $shot->setChromePath($chromePath);
            }
            if (config('browsershot.no_sandbox', false)) {
                $shot->noSandbox();
            }

            $shot->format('A4')
                ->showBackground()
                ->margins(0, 0, 0, 0)
                ->scale(1.0)
                ->timeout(60000)
                ->save($disk->path($temporaryPath));

            if (!$disk->exists($temporaryPath) || !$disk->put($path, $disk->get($temporaryPath))) {
                throw new \RuntimeException('The regenerated boarding-pass PDF could not be stored.');
            }

            $file = File::withTrashed()
                ->where('booking_id', $booking->id)
                ->where('table_name', 'BookingItem')
                ->where('table_row_id', $bookingItem->id)
                ->where('type_file_id', 6)
                ->latest('id')
                ->first() ?? new File();

            $file->fill([
                'team_id' => $bookingItem->team_id,
                'table_name' => 'BookingItem',
                'table_row_id' => $bookingItem->id,
                'file_name' => basename($path),
                'file_type' => 'application/pdf',
                'type_file_id' => 6,
                'path' => $path,
                'booking_id' => $booking->id,
            ]);
            $file->deleted_at = null;
            $file->save();

            $this->logAudit('Boarding pass regenerated', $booking, $bookingItem, [
                'path' => $path,
            ]);
        } catch (\Throwable $e) {
            Log::error('Boarding pass regeneration failed', [
                'booking_id' => $booking->id,
                'booking_item_id' => $bookingItem->id,
                'message' => $e->getMessage(),
            ]);

            return back()->with('error', 'The boarding pass could not be regenerated. Please try again or check the server logs.');
        } finally {
            $disk->delete($temporaryPath);
        }

        return back()->with('success', 'Boarding pass regenerated.');
    }

    public function guestLinks(Request $request, Booking $booking)
    {
        $this->assertBookingBelongsToTeam($booking);

        $validated = $request->validate([
            'customer_id' => 'nullable|exists:customers,id',
            'booking_item_id' => 'nullable|exists:booking_items,id',
        ]);

        $customer = Customer::find($validated['customer_id'] ?? $booking->customer_id);
        $booking->load(['booking_items.booking_inventory.inventory_time_slot']);

        return response()->json([
            'recipient' => $customer?->email_address,
            'customer_name' => $customer?->full_name ?? $booking->lead_name,
            'links' => $this->buildGuestLinks($booking, $customer, $validated['booking_item_id'] ?? null),
        ]);
    }

    private function signedCheckinLink(Booking $booking, BookingItem $bookingItem, Customer $customer): string
    {
        $bookingInventory = $bookingItem->booking_inventory;
        $bookingDate = $bookingInventory?->getRawOriginal('date') ?? $bookingInventory?->date;
        $startTime = $bookingInventory?->inventory_time_slot?->start_time;
        $expiresAt = now()->addDays(7);

        if ($bookingDate && $startTime) {
            try {
                $activityStart = Carbon::parse(trim("{$bookingDate} {$startTime}"), config('app.timezone'));
                if ($activityStart->isFuture()) {
                    $expiresAt = $activityStart;
                }
            } catch (\Throwable $e) {
                Log::warning('Manual guest check-in link expiry fallback used', [
                    'booking_id' => $booking->id,
                    'booking_item_id' => $bookingItem->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return URL::temporarySignedRoute(
            'front.booking-questionnaire.checkin',
            $expiresAt,
            array_filter([
                'reference' => $booking->reference,
                'customer' => $customer->id,
                'booking_item_id' => $bookingItem->id,
            ], static fn($value) => $value !== null && $value !== '')
        );
    }

    private function buildGuestLinks(Booking $booking, ?Customer $customer, ?int $bookingItemId = null): array
    {
        $links = [
            [
                'key' => 'invoice',
                'label' => 'View Invoice',
                'url' => URL::signedRoute(
                    'front.invoices.signed',
                    ['booking' => $booking->id]
                ),
            ],
            [
                'key' => 'payment',
                'label' => 'Make Payment',
                'url' => URL::signedRoute(
                    'front.payment.booking.signed',
                    ['booking' => $booking->id]
                ),
            ],
        ];

        return $links;
    }

    private function latestInvoicePdfPath(Booking $booking): ?string
    {
        $file = File::where('booking_id', $booking->id)
            ->where('type_file_id', 4)
            ->latest('id')
            ->first();

        return $this->publicStoragePath($file);
    }

    private function latestBoardingPassPdfPath(BookingItem $bookingItem): ?string
    {
        $file = File::where('booking_id', $bookingItem->booking_id)
            ->where('type_file_id', 6)
            ->where('table_row_id', $bookingItem->id)
            ->latest('id')
            ->first();

        return $this->publicStoragePath($file);
    }

    private function publicStoragePath(?File $file): ?string
    {
        // File::path is presented as a public URL; storage operations need the persisted relative path.
        $relativePath = $file?->getRawOriginal('path');

        if (!$relativePath || !Storage::disk('public')->exists($relativePath)) {
            return null;
        }

        return Storage::disk('public')->path($relativePath);
    }

    private function assertBookingBelongsToTeam(Booking $booking): void
    {
        abort_if((int) $booking->team_id !== (int) auth()->user()->team_id, 403);
    }

    public function calendar(Request $request)
    {
        // dd($request->all());
        $activityId = $request->input('activity_id');
        $viewMode   = $request->input('view_mode', 'week');
        $startDate  = Carbon::parse($request->input('start_date', now()));
        $viewMode != 'day' ? $startDate->addDays(-2) : $startDate;
        $startTime = $request->input('start_time');
        $totalRequested = (int) $request->input('adults', 0) + (int) $request->input('children', 0);
        if ($request->boolean('ignore_requested_pax')) {
            $totalRequested = 0;
        }

        $days = match ($viewMode) {
            'day'   => 1,
            'week'  => 7,
            'month' => 30,
            default => 7
        };

        $endDate = (clone $startDate)->addDays($days - 1);

        $season  = Season::findOrFail($activityId);
        $service = Service::findOrFail($season->service_id);

        $inventory = Inventory::with(['inventory_type_days', 'inventory_time_slots'])
            ->where('season_id', $season->id)
            ->first();

        // booking data
        $rawBookingData = DB::table('bookings as b')
            ->leftJoin('booking_items as items', 'items.booking_id', '=', 'b.id')
            ->leftJoin('booking_inventories as bi', 'bi.booking_item_id', '=', 'items.id')
            ->leftJoin('inventory_type_days as itd', 'itd.id', '=', 'bi.inventory_type_day_id')
            ->leftJoin('type_days as td', 'td.id', '=', 'itd.type_day_id')
            ->leftJoin('inventory_time_slots as its', 'its.id', '=', 'bi.inventory_time_slot_id')
            ->leftJoin('inventory_overrides as io', 'io.id', '=', 'bi.inventory_override_id')
            ->where('items.inventory_id', $inventory->id)
            ->where('items.team_id', auth()->user()->team_id)
            ->whereNull('b.deleted_at')
            ->where(function ($query) {
                $query->whereNull('b.payment_window_expired_at')
                    ->orWhere('b.status_payment_id', 2);
            })
            ->whereNull('items.deleted_at')
            ->whereNull('bi.deleted_at')
            ->whereBetween('bi.date', [$startDate->toDateString(), $endDate->toDateString()])
            ->select([
                'bi.date',
                'td.name as day',
                'its.start_time as time',
                DB::raw('SUM(bi.pax) as total')
            ])
            ->groupBy('bi.date', 'td.name', 'its.start_time')
            ->get();

        $bookingData = $rawBookingData->keyBy(fn($row) => $row->date . '_' . $row->time);

        if (config('app.debug')) {
            Log::info('Calendar capacity debug', [
                'activity_id' => $activityId,
                'inventory_id' => $inventory->id,
                'season_id' => $season->id,
                'service_id' => $service->id,
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'start_time_param' => $startTime,
                'totals_at_10' => $rawBookingData
                    ->filter(fn($row) => $row->time === '10:00:00')
                    ->values()
                    ->all(),
                'totals_all' => $rawBookingData->values()->all(),
            ]);
        }

        // allowed days from inventory


        // build schedule (still extendable with promo/closeout)
        $currentBooking = null;
        if ($request->filled('current_booking_date') && $request->filled('current_booking_time')) {
            $currentBooking = [
                'date' => $request->input('current_booking_date'),
                'time' => $request->input('current_booking_time'),
                'pax' => (int) $request->input('current_booking_pax', 0),
            ];
        }
        $schedule = ServiceCalendarBuilder::build(
            $inventory,
            $season,
            $service,
            $bookingData,
            $startDate,
            $endDate,
            $totalRequested,
            $startTime,
            $currentBooking,
            true
        );

        return response()->json([
            'schedule' => $schedule,
            'days'     => collect(CarbonPeriod::create($startDate, $endDate))
                ->map(fn(\Carbon\Carbon $d) => $d->format('D d'))
                ->values(),
            'message'  => '',
        ]);
    }

    public function calendar1(Request $request)
    {
        //dd($request->all());
        $activityId = $request->input('activity_id');
        $viewMode = $request->input('view_mode', 'week');
        $startDate = Carbon::parse($request->input('start_date', now()));
        $viewMode != 'day' ? $startDate->addDays(-2) : $startDate;
        $startTime = $request->input('start_time');
        $totalRequested = (int) $request->input('adults', 0) + (int) $request->input('children', 0);
        $days = match ($viewMode) {
            'day' => 1,
            'week' => 7,
            'month' => 30,
            default => 7
        };
        $endDate = (clone $startDate)->addDays($days - 1);
        //dd($endDate);
        $season = Season::findOrFail($activityId);
        $service = Service::findOrFail($season->service_id);



        $inventory = Inventory::with(['inventory_type_days', 'inventory_time_slots'])->where('season_id', $season->id)->first();
        //dd($inventory);
        if ($startDate->lt(Carbon::parse($season->start_date)) || $endDate->gt(Carbon::parse($season->end_date))) {
            return response()->json([
                'schedule' => [],
                'days' => [],
                'message' => 'Selected date is outside the inventory availability period.',
            ], 200); // Or 200 with flag
        }

        if (true) {
            //DB::enableQueryLog();
            $excludeBookingItemId = $request->input('booking_item_id');
            $bookingData = DB::table('bookings as b')
                ->leftJoin('booking_inventories as bi', 'bi.booking_id', '=', 'b.id')
                ->leftJoin('inventory_type_days as itd', 'itd.id', '=', 'bi.inventory_type_day_id')
                ->leftJoin('type_days as td', 'td.id', '=', 'itd.type_day_id')
                ->leftJoin('inventory_time_slots as its', 'its.id', '=', 'bi.inventory_time_slot_id')
                ->leftJoin('inventory_overrides as io', 'io.id', '=', 'bi.inventory_override_id')
                ->where('b.inventory_id', $activityId)
                ->where('b.team_id', auth()->user()->team_id)
                ->whereNull('b.deleted_at')
                ->where(function ($query) {
                    $query->whereNull('b.payment_window_expired_at')
                        ->orWhere('b.status_payment_id', 2);
                })
                ->whereNull('bi.deleted_at')
                ->whereBetween('bi.date', [$startDate->toDateString(), $endDate->toDateString()])
                ->select([
                    'bi.date',
                    'td.name as day',
                    'its.start_time as time',
                    DB::raw('SUM(bi.pax) as total')
                ])
                ->groupBy('bi.date', 'td.name', 'its.start_time')
                ->get()
                ->keyBy(fn($row) => $row->date . '_' . $row->time);
            //dd(DB::getQueryLog());
        }
        // dd($bookingData);

        //dd($inventory);
        $allowedDays = $inventory->inventory_type_days->pluck('type_day_id')->toArray();

        $closeouts = Closeout::where('service_id', $inventory->service_id)
            ->where('season_id', $inventory->season_id)
            ->get();
        //dd($closeouts);
        $blockedDates = $closeouts->flatMap(function ($c) {
            logger("Closeout: {$c->start_date} to {$c->end_date}");
            // $start = Carbon::parse($c->start_date);
            // $end = Carbon::parse($c->end_date);

            // return CarbonPeriod::create($start, $end)
            //     ->map(fn($d) => $d->format('Y-m-d'));

            $start = Carbon::parse($c->start_date);
            $end = Carbon::parse($c->end_date);

            $dates = CarbonPeriod::create($start, $end)->toArray();
            logger("Generated dates: ", $dates);

            return collect($dates)->map(fn($d) => $d->format('Y-m-d'));
        })->unique()->values()->toArray();
        logger("blocked Dates: ", $blockedDates);
        $timeSlots = $inventory->inventory_time_slots
            ->when($startTime, function ($collection, $startTime) {
                // filter the collection by start_time
                return $collection->where('id', $startTime);
            })
            ->pluck('start_time')
            ->unique()->sort();
        //dd($timeSlots);
        $schedule = [];

        foreach ($timeSlots as $time) {
            $row = [
                'time' => $time,
                'days' => []
            ];

            foreach (CarbonPeriod::create($startDate, $endDate) as $date) {
                $label = $date->format('D d');
                $dayOfWeek = $date->dayOfWeekIso;
                $dateStr = $date->toDateString();

                if (!in_array($dayOfWeek, $allowedDays)) {
                    $row['days'][$label] = [
                        'date' => $date->format('Y-m-d'),
                        'slots' => 0,
                        'status' => 'unavailable',
                        'note' => 'Not an allowed day',
                    ];
                    continue;
                }

                if (in_array($dateStr, $blockedDates)) {
                    $row['days'][$label] = [
                        'date' => $date->format('Y-m-d'),
                        'slots' => 0,
                        'status' => 'blocked',
                        'note' => 'Blocked due to closeout',
                    ];
                    continue;
                }

                // once we have the booking data, we can calculate the remaining slots
                if (true) {
                    $dateTimeStr = $dateStr . '_' . $time;
                    $booked = $bookingData[$dateTimeStr]->total ?? 0;
                    $remaining = $service->capacity - $booked;
                    if ($remaining < $totalRequested) {
                        $row['days'][$label] = [
                            'date' => $date->format('Y-m-d'),
                            'slots' => $remaining,
                            'status' => 'full',
                            'note' => 'Fully booked',
                        ];
                    } else {
                        $row['days'][$label] = [
                            'date' => $date->format('Y-m-d'),
                            'slots' => $remaining,
                            'status' => 'available',
                            'rake_rate_adult' => $season->rake_rate_adult,
                        ];
                    }
                }
                // if we don't have the booking data, we can't calculate the remaining slots
                if (false) {
                    $row['days'][$label] = [
                        'date' => $date->format('Y-m-d'),
                        'slots' => $service->capacity,
                        'status' => 'available',
                        'rake_rate_adult' => $season->rake_rate_adult,
                    ];
                }
            }

            $schedule[] = $row;
        }
        logger("schedule: ", $schedule);


        return response()->json([
            'schedule' => $schedule,
            'days' => collect(CarbonPeriod::create($startDate, $endDate))
                ->map(fn(\Carbon\Carbon $d) => $d->format('D d'))
                ->values(),
            'message' => '',
        ]);
    }

    public function calculate(Request $request)
    {
        $data = $request->validate([
            'service_id'   => 'required|exists:services,id',
            'season_id'    => 'required|exists:seasons,id',
            'wholesaler_id' => 'nullable|exists:wholesalers,id',
            'wholesaler_rate_id' => 'nullable|exists:wholesaler_rates,id',
            'allow_historical_wholesaler_rate' => 'nullable|boolean',
            'promo_code'   => 'nullable|string',
            'promotion_id' => 'nullable|exists:promotions,id',
            'invoice_discount_id' => 'nullable|exists:discounts,id',
            'pax_groups'   => 'required|array|min:1',
            'pax_groups.*.type' => 'required|in:adult,child,guide',
            'pax_groups.*.count' => 'required|integer|min:0',
            'pax_groups.*.discount_id' => 'nullable|exists:discounts,id',
            'booking_date' => 'required|date',
        ]);

        try {
            $data['team_id'] = auth()->user()->team_id;

            if (!empty($data['wholesaler_id'])) {
                $rateQuery = WholesalerRate::where('wholesaler_id', $data['wholesaler_id'])
                    ->where('season_id', $data['season_id'])
                    ->where('service_id', $data['service_id'])
                    ->where('team_id', $data['team_id'])
                    ->whereHas('wholesaler');

                if (!empty($data['wholesaler_rate_id'])) {
                    $activityDate = $data['booking_date'];
                    $rateQuery->whereKey($data['wholesaler_rate_id']);

                    if (empty($data['allow_historical_wholesaler_rate'])) {
                        $rateQuery->where('is_active', true)
                            ->where(function ($query) use ($activityDate) {
                            $query->whereNull('effective_from')
                                ->orWhereDate('effective_from', '<=', $activityDate);
                            })
                            ->where(function ($query) use ($activityDate) {
                                $query->whereNull('effective_to')
                                    ->orWhereDate('effective_to', '>=', $activityDate);
                            });
                    }
                } else {
                    $activityDate = $data['booking_date'];
                    $rateQuery
                        ->where('is_active', true)
                        ->where(function ($query) use ($activityDate) {
                            $query->whereNull('effective_from')
                                ->orWhereDate('effective_from', '<=', $activityDate);
                        })
                        ->where(function ($query) use ($activityDate) {
                            $query->whereNull('effective_to')
                                ->orWhereDate('effective_to', '>=', $activityDate);
                        });
                }

                if (!$rateQuery->exists()) {
                    return response()->json([
                        'message' => 'The selected wholesaler does not have rates for this season/date. Please choose another rate or recalculate from rack.',
                    ], 422);
                }
            }

            $pricing = app(PricingService::class)->calculate($data);
            if ((!empty($data['promo_code']) || !empty($data['promotion_id'])) && empty($pricing['applied_promotion'])) {
                return response()->json([
                    'message' => 'No promo was found for that code, service, and date period. Please use the info icon to confirm available promotions and correct promo names.',
                ], 422);
            }

            $formatRates = fn(array $values) => array_map(
                fn($value) => number_format((float) $value, 2, '.', ''),
                $values
            );

            return response()->json([
                'base_rates'         => $formatRates($pricing['base_rates'] ?? []),
                'applied_rates'      => $formatRates($pricing['applied_rates'] ?? []),
                'applied_promotion'  => $pricing['applied_promotion'],
                'applied_wholesaler_rate' => $pricing['applied_wholesaler_rate'] ?? null,
                'applied_discounts'  => $pricing['applied_discounts'],
                'total_price'        => number_format((float) ($pricing['total_price'] ?? 0), 2, '.', ''),
                'line_items'         => $pricing['line_items'] ?? [],
                'totals_by_type'     => $pricing['totals_by_type'] ?? [],
                'discount_lines'     => $pricing['discount_lines'] ?? [],
            ]);
        } catch (\Throwable $e) {
            Log::error('Pricing calculation failed', [
                'message' => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
                'input'   => $request->all(),
            ]);
            return response()->json([
                'error' => 'Calculation failed.',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function calculate1(Request $request)
    {
        //dd($request->all());
        $data = $request->validate([
            'service_id' => 'required|exists:services,id',
            'season_id' => 'required|exists:seasons,id',
            'wholesaler_id' => 'nullable|exists:wholesalers,id',
            'wholesaler_rate_id' => 'nullable|exists:wholesaler_rates,id',
            'promo_code' => 'nullable|string',
            'booking_date' => 'required|date',
            // pax_groups: [{ type: "adult", count: 2, discount_id: null }, ...]
            'pax_groups' => 'required|array|min:1',
            'pax_groups.*.type' => 'required|in:adult,child,guide',
            'pax_groups.*.count' => 'required|integer|min:0',
            'pax_groups.*.discount_id' => 'nullable|exists:discounts,id',
        ]);

        $season = Season::findOrFail($data['season_id']);

        // Step 1: Base rack rates
        $rates = [
            'adult' => $season->price_adult,
            'child' => $season->price_child,
            'guide' => $season->price_guide,
        ];

        // Step 2: Override with wholesaler rates if set
        if (!empty($data['wholesaler_id'])) {
            $wr = WholesalerRate::where('wholesaler_id', $data['wholesaler_id'])
                ->where('season_id', $season->id)
                ->whereHas('wholesaler')
                ->first();
            if ($wr) {
                $rates['adult'] = $wr->price_adult ?? $rates['adult'];
                $rates['child'] = $wr->price_child ?? $rates['child'];
                $rates['guide'] = $wr->price_guide ?? $rates['guide'];
            }
        }

        $appliedDiscounts = [];
        $appliedPromo = null;
        $total = 0;

        // Step 3: Apply promotion (mutually exclusive with discounts)
        if (!empty($data['promo_code'])) {
            $promo = Promotion::where('promo_code', $data['promo_code'])
                ->where('service_id', $data['service_id'])
                ->whereDate('booking_start_date', '<=', $data['booking_date'])
                ->whereDate('booking_end_date', '>=', $data['booking_date'])
                ->first();
            //dd($promo);
            if ($promo) {
                $appliedPromo = $promo;
                $params = $promo->params ? json_decode($promo->params, true) : [];
                $paxCount = collect($data['pax_groups'])->sum('count');

                switch ($promo->type) {
                    case 'percent':
                        foreach ($rates as $k => $v) {
                            $rates[$k] = $v - ($v * ($promo->value / 100));
                        }
                        break;
                    case 'time_slot':
                        foreach ($rates as $k => $v) {
                            $rates[$k] = $v - ($v * ($promo->value / 100));
                        }
                        break;
                    case 'fixed_value':
                        $adultCount = collect($data['pax_groups'])->where('type', 'adult')->sum('count');
                        $childCount = collect($data['pax_groups'])->where('type', 'child')->sum('count');
                        $guideCount = collect($data['pax_groups'])->where('type', 'guide')->sum('count');
                        $totalPax = $adultCount + $childCount;
                        $baseTotal = ($rates['adult'] * $adultCount) + ($rates['child'] * $childCount) + ($rates['guide'] * $guideCount);

                        $discount = (float) $promo->value;
                        $mode = (string) (($params['fixed_value_mode'] ?? null) ?? 'booking'); // booking|per_pax
                        if ($mode === 'per_pax') {
                            $discount = $discount * $totalPax;
                        }

                        if ($baseTotal > 0) {
                            $targetTotal = max(0, $baseTotal - $discount);
                            $multiplier = $targetTotal / $baseTotal;
                            foreach ($rates as $k => $v) {
                                $rates[$k] = max(0, $v * $multiplier);
                            }
                        }
                        break;

                    case 'graduated':
                        if (!empty($params['lookup'][$paxCount])) {
                            // Override total directly, skip per-pax logic
                            $total = $params['lookup'][$paxCount];
                            $formatRates = fn(array $values) => array_map(
                                fn($value) => number_format((float) $value, 2, '.', ''),
                                $values
                            );
                            return response()->json([
                                'base_rates' => $formatRates([
                                    'adult' => $season->price_adult,
                                    'child' => $season->price_child,
                                    'guide' => $season->price_guide,
                                ]),
                                'applied_rates' => $formatRates($rates),
                                'applied_discount' => null,
                                'applied_promotion' => [
                                    'id' => $promo->id,
                                    'name' => $promo->name,
                                    'type' => $promo->type,
                                    'value' => $promo->value,
                                ],
                                'total_price' => number_format((float) $total, 2, '.', ''),
                            ]);
                        }
                        break;

                    case 'varied_child':
                        if (!empty($params['min_adults']) && !empty($params['child_discount_percent'])) {
                            $adultCount = collect($data['pax_groups'])->where('type', 'adult')->sum('count');
                            if ($adultCount >= $params['min_adults']) {
                                $rates['child'] = $rates['child'] - ($rates['child'] * ($params['child_discount_percent'] / 100));
                            }
                        }
                        break;

                    case 'volume_discount':
                        foreach ($params['tiers'] ?? [] as $tier) {
                            if ($paxCount >= $tier['pax']) {
                                if ($tier['type'] === 'percent') {
                                    foreach ($rates as $k => $v) {
                                        $rates[$k] = $v - ($v * ($tier['value'] / 100));
                                    }
                                } elseif ($tier['type'] === 'fixed_value') {
                                    $adultCount = collect($data['pax_groups'])->where('type', 'adult')->sum('count');
                                    $childCount = collect($data['pax_groups'])->where('type', 'child')->sum('count');
                                    $guideCount = collect($data['pax_groups'])->where('type', 'guide')->sum('count');
                                    $baseTotal = ($rates['adult'] * $adultCount) + ($rates['child'] * $childCount) + ($rates['guide'] * $guideCount);
                                    if ($baseTotal > 0) {
                                        $targetTotal = max(0, $baseTotal - (float) $tier['value']);
                                        $multiplier = $targetTotal / $baseTotal;
                                        foreach ($rates as $k => $v) {
                                            $rates[$k] = max(0, $v * $multiplier);
                                        }
                                    }
                                }
                            }
                        }
                        break;
                }
            }
        }

        // Step 4: If no promo, apply per-pax discounts
        if (!$appliedPromo) {
            foreach ($data['pax_groups'] as $group) {
                $rate = $rates[$group['type']];
                if (!empty($group['discount_id'])) {
                    $discount = Discount::find($group['discount_id']);
                    if ($discount) {
                        $appliedDiscounts[] = $discount;
                        $rate -= ($rate * ($discount->percent_off / 100));
                    }
                }
                $total += $rate * $group['count'];
            }
        } else {
            // Promo applied: recalc total with adjusted promo rates
            foreach ($data['pax_groups'] as $group) {
                $rate = $rates[$group['type']];
                $total += $rate * $group['count'];
            }
        }

        $formatRates = fn(array $values) => array_map(
            fn($value) => number_format((float) $value, 2, '.', ''),
            $values
        );
        return response()->json([
            'base_rates' => $formatRates([
                'adult' => $season->price_adult,
                'child' => $season->price_child,
                'guide' => $season->price_guide,
            ]),
            'applied_rates' => $formatRates($rates),
            'applied_discounts' => array_map(fn($d) => [
                'id' => $d->id,
                'name' => $d->name,
            ], $appliedDiscounts),
            'applied_promotion' => $appliedPromo ? [
                'id' => $appliedPromo->id,
                'name' => $appliedPromo->name,
                'type' => $appliedPromo->type,
                'value' => $appliedPromo->value,
            ] : null,
            'total_price' => number_format((float) $total, 2, '.', ''),
        ]);
    }

    public function invoiceDownload(Booking $booking)
    {
        $renderService = app(RendererService::class);
        //dd($booking);
        $sessionId = session()->getId() ?? null;
        //logger()->info('sessionId inertia ' . $sessionId);
        if ($sessionId != $booking->session_id || $booking->status_payment_id != 1) {
            return redirect()->route('front.legacy.welcome');
        }

        $booking = Booking::with('team.file_logo', 'booking_items', 'booking_items.customers', 'booking_items.booking_fee')->find($booking->id);
        $teamId = $booking->team_id;

        $template = InvoiceTemplate::where('is_default', true)
            ->where('type_invoice_id', 1) // invoice
            ->where('team_id', $teamId)
            ->first();

        if (!$booking) {
            $voucher = GiftVoucher::where('session_id', $sessionId)->where('status_payment_id', 1)->first();
            $customer = collect([
                'full_name'     => $voucher?->full_name,
                'email_address' => $voucher?->email_address,
                'contact_number' => $voucher?->contact_number,
            ]);
            $count = $voucher?->gift_voucher_items?->count();
            $items = $voucher?->gift_voucher_items->first();
            $teamId = $voucher?->booking_id;
        } else {
            $customer = Customer::find($booking?->customer_id);
            $items = $booking?->booking_items->first();
            $count = $booking?->booking_items?->count();
        }


        //  Load Blade view with data
        $invoiceTypeId = $this->getTypeInvoiceId(TypeInvoice::SLUG_STD);
        $invoice = Invoice::where('booking_id', $booking->id)
            ->when($invoiceTypeId, fn($query) => $query->where('type_invoice_id', $invoiceTypeId))
            ->first();
        $data = $renderService->invoice($booking, $customer, $invoice);
        $invoicePdf = Pdf::loadView('invoices.invoice', $data);

        // Optional: tweak DOMPDF options
        $invoicePdf->setPaper('A4', 'portrait');

        //  Download or stream PDF
        //return $pdf->download('invoice-' . $data['invoice']['number'] . '.pdf');
        return $invoicePdf->stream(); // to preview in browser

        // $html = $this->renderTemplate($template->content, $data);

        // $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html);

        // return $pdf->stream("invoice-{$booking->id}.pdf");
        // or ->download("invoice-{$invoice->id}.pdf");
    }

    public function detailDownload(Booking $booking)
    {

        if (!$booking || $booking?->id == null) {
            return;
        }

        $bookingItem = BookingItem::with('booking', 'booking.team', 'booking.team.file_logo', 'customers', 'booking_inventory.inventory_time_slot', 'booking_inventory.inventory_type_day.type_day', 'booking_fee')
            ->where('booking_id', $booking->id)->first(); // ->get();
        $data = $this->getPassDetails($bookingItem);

        $html = view('pdfs.boarding-pass', ['data' => $data])->render();

        $dir = "pass/{$bookingItem->id}";
        $random = rand(1, 100);
        $file = "{$dir}/boarding_pass_{$random}{$bookingItem->id}.pdf";
        $disk = Storage::disk('public');
        $fullPath = $disk->path($file);
        Log::info('boarding pass ' . var_export($fullPath, true));
        Log::info('boarding pass ' . var_export($file, true));
        Log::info('boarding pass ' . var_export($dir, true));

        if (!$disk->exists($file)) {
            $disk->makeDirectory($dir);

            $chromePath = config('browsershot.chrome_path');
            if (empty($chromePath)) {
                Log::warning('Browsershot chrome path not resolved; using default detection.', [
                    'env_path' => env('BROWSERSHOT_CHROME_PATH'),
                ]);
            }
            $shot = Browsershot::html($html);
            if (!empty($chromePath)) {
                $shot->setChromePath($chromePath);
            }
            if (config('browsershot.no_sandbox', false)) {
                $shot->noSandbox();
            }
            $shot->format('A4')
                ->showBackground()
                ->margins(0, 0, 0, 0)
                ->scale(1.0)
                ->timeout(60000)
                ->save($fullPath);
        }

        return response()->download($fullPath);
    }

    private function getTypeInvoiceId(string $slug): ?int
    {
        return TypeInvoice::where('slug', $slug)->value('id');
    }

    private function getDefaultInvoiceTemplate(?int $typeInvoiceId, ?int $teamId = null, bool $allowNull = false): ?InvoiceTemplate
    {
        $query = InvoiceTemplate::where('is_default', true)
            ->when($typeInvoiceId, fn($q) => $q->where('type_invoice_id', $typeInvoiceId));

        if ($teamId) {
            $template = (clone $query)->where('team_id', $teamId)->first();
            if ($template) {
                return $template;
            }
        }

        $template = $query->first();
        if ($template || $allowNull) {
            return $template;
        }

        throw new \RuntimeException('No default invoice template found.');
    }
}
