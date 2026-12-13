<?php

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateCustomerManifestRequest;
use App\Mail\CheckInMail;
use App\Models\Alert;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\BookingQuestionnaire;
use App\Models\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Models\Continent;
use App\Models\Country;
use App\Models\Customer;
use App\Models\CustomerManifest;
use App\Models\Email;
use App\Models\File;
use App\Models\LookupItem;
use App\Models\Quesionnaire;
use App\Models\Question;
use App\Models\QuestionAnswer;
use App\Models\Questionnaire;
use App\Models\QuestionnaireAnswer;
use App\Models\QuestionSite;
use App\Models\Service;
use App\Models\Season;
use App\Models\State;
use App\Models\TypeAlert;
use App\Models\TypeConfirmation;
use App\Models\TypeGroup;
use App\Models\TypeReferral;
use App\Models\TypeFile;
use App\Models\User;
use App\Services\IndemnityDocumentService;
use App\Services\KarkloofIndemnity;
use App\Services\QuestionnaireSeeder;
use App\Services\EmailDispatchService;
use Barryvdh\DomPDF\Facade\Pdf;
use DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Illuminate\Support\Facades\URL;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Storage;

class BookingQuestionnaireController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // TODO: This index is currently public; consider auth-guarding it to avoid exposing bookings.
        $bookingDate = $request->query('booking_date');
        try {
            $bookingDate = $bookingDate ? Carbon::parse($bookingDate)->toDateString() : now()->toDateString();
        } catch (\Throwable $e) {
            $bookingDate = now()->toDateString();
        }

        $booking_items = BookingItem::with([
            'service',
            'booking.files',
            'customers',
            'customer_manifests',
            'booking_detail',
            'booking_fee',
            'booking_inventory',
        ])
            ->whereHas('booking_inventory', function ($query) use ($bookingDate) {
                $query->whereDate('date', $bookingDate);
            })
            ->get();
        //dd($booking_items);

        $formatted = $booking_items->map(function ($booking_item) {

            try {
                $price = $booking_item->booking_fee->tot_amount;
                $paid = $booking_item->booking_fee->tot_paid;
                $due = $price - $paid;


                $customers = $booking_item->paxWithCustomers();
                //dd($booking_item);
                $info = [
                    'id' => $booking_item->booking->id,
                    'booking_item_id' => $booking_item->id,
                    'service_id' => $booking_item->service_id,
                    'service_name' => $booking_item->service->name,
                    'reference' => $booking_item->booking->reference,
                    'lead_name' => $booking_item->booking->lead_name . ' - ' . $booking_item->service->name,
                    'lead_id' => $booking_item->booking->customer_id,
                    'customers' => $customers,
                ];
                //dd($info);
                return $info;
            } catch (\Throwable $e) {
                Log::error('Booking', [
                    'message' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                    'input' => $booking_item,
                ]);
                //dd($booking_item);
                return null;
            }
        });
        //dd($formatted);
        return Inertia::render('Questionnaire-Welcome', [
            'bookings' => $formatted,
        ]);
    }

    public function reference($reference)
    {
        //dd($reference);
        $booking = Booking::with('booking_items.customers', 'booking_items.customer_manifests')->where('reference', $reference)->first();
        //dd($booking);
        if (!$booking) {
            return response()->json([
                'success' => false,
                'error' => 'Booking not found',
            ], 200);
        }
        return response()->json([
            'success' => true,
            'booking' => $booking,
        ], 200);
    }

    protected function resolveCheckinExpiry(?BookingItem $bookingItem): ?Carbon
    {
        if (!$bookingItem) {
            return null;
        }

        $bookingItem->loadMissing(['booking_inventory.inventory_time_slot']);
        $bookingInventory = $bookingItem->booking_inventory;
        $bookingDate = $bookingInventory?->getRawOriginal('date') ?? $bookingInventory?->date;
        $startTime = $bookingInventory?->inventory_time_slot?->start_time;

        if (!$bookingDate || !$startTime) {
            if (config('app.debug')) {
                Log::info('Check-in expiry could not be resolved', [
                    'booking_item_id' => $bookingItem->id,
                    'booking_id' => $bookingItem->booking_id ?? null,
                    'team_id' => $bookingItem->team_id ?? $bookingItem->booking?->team_id ?? null,
                    'booking_inventory_id' => $bookingInventory?->id,
                    'booking_date' => $bookingDate,
                    'inventory_time_slot_id' => $bookingInventory?->inventory_time_slot_id,
                    'has_inventory_time_slot' => (bool) $bookingInventory?->inventory_time_slot,
                    'inventory_time_slot_start_time' => $bookingInventory?->inventory_time_slot?->start_time,
                    'inventory_override_id' => $bookingInventory?->inventory_override_id,
                ]);
            }
            return null;
        }

        try {
            $startDateTime = Carbon::parse(trim("{$bookingDate} {$startTime}"), config('app.timezone'));
        } catch (\Throwable $e) {
            if (config('app.debug')) {
                Log::warning('Check-in expiry date parse failed', [
                    'booking_item_id' => $bookingItem->id,
                    'booking_date' => $bookingDate,
                    'start_time' => $startTime,
                    'exception' => $e->getMessage(),
                ]);
            }
            return null;
        }

        return $startDateTime->copy()->addHours(3);
    }

    public function signed(Request $request)
    {
        $validated = $request->validate([
            'booking_item_id' => 'required|integer',
            'reference' => 'required|string',
        ]);

        if (!$validated) {
            return response()->json([
                'success' => false,
                'error' => 'Something went wrong while saving your booking. Please try again.',
            ], 500);
        }

        $bookingItem = BookingItem::with(['booking_inventory.inventory_time_slot'])->find($request->booking_item_id);
        if (!$bookingItem) {
            return Inertia::render('Front/BookingQuestionnaire/Expired', [
                'message' => 'Booking not found. Please contact your booking agent for assistance.',
                'activityDate' => null,
                'activityOver' => false,
            ]);
        }
        $expiresAt = $this->resolveCheckinExpiry($bookingItem);
        if (!$expiresAt) {
            return Inertia::render('Front/BookingQuestionnaire/Expired', [
                'message' => 'Activity start time is not set. Please contact your booking agent to confirm activity start time.',
                'activityDate' => $bookingItem?->booking_inventory?->getRawOriginal('date'),
                'activityOver' => false,
            ]);
        }

        $url = URL::temporarySignedRoute(
            'front.booking-questionnaire.checkin',
            $expiresAt,
            [
                'booking_item_id' => $request->booking_item_id,
                'reference' => $request->reference,
            ]
        );
        return Inertia::location($url);
    }

    public function checkin(Request $request)
    {
        // dd($request->all());
        try {
            $bookingItem = BookingItem::with([
                'booking',
                'service',
                'booking_inventory.inventory_time_slot',
                'customers',
                'customer_manifests',
            ])
                ->where('id', $request->booking_item_id)
                ->first();
            //dd($bookingItem);
            //dd($request->all());
            $user = auth()->user();
            $customerId = $request->customer ?? null; // your passed in customer ID

            if (!$bookingItem) {
                return response()->json([
                    'success' => false,
                    'error' => 'Booking not found',
                ], 200);
            }
            $indemnityDocument = IndemnityDocumentService::documentForTeam((int) ($bookingItem->booking?->team_id ?? $bookingItem->team_id));
            $this->rememberIndemnityView($request, (int) $bookingItem->id, $customerId ? (int) $customerId : null, $indemnityDocument['version'] ?? IndemnityDocumentService::VERSION);

            $questionnaire = Questionnaire::where('service_id', $bookingItem->service_id)
                ->where('season_id', $bookingItem->season_id)
                ->first();
            if (!$questionnaire && $bookingItem->season_id) {
                $season = Season::find($bookingItem->season_id);
                if ($season) {
                    app(QuestionnaireSeeder::class)->seedForSeason($season);
                }
            }
            $serviceId = $bookingItem->service_id;
            $seasonId = $bookingItem->season_id;
            if ($seasonId && !QuestionSite::where('service_id', $serviceId)->where('season_id', $seasonId)->exists()) {
                $season = Season::find($seasonId);
                if ($season) {
                    app(QuestionnaireSeeder::class)->seedForSeason($season);
                }
            }

            $questions = Question::where('is_visible', true)
                ->whereHas('question_sites', function ($q) use ($serviceId, $seasonId) {
                    $q->where('service_id', $serviceId)
                        ->where('season_id', $seasonId);
                })
                ->with(['question_sites' => function ($q) use ($serviceId, $seasonId) {
                    $q->where('service_id', $serviceId)
                        ->where('season_id', $seasonId);
                }])
                ->where('type', 'indemnity')
                ->get()
                ->map(function ($question) {
                    $site = $question->question_sites->first();
                    if (!$site) {
                        return null;
                    }

                    $enabled = $question->is_disabled ? true : (bool) $site->enabled;
                    if (!$enabled) {
                        return null;
                    }

                    $options = $question->options;
                    if ($question->is_custom && !empty($site->custom_options)) {
                        $options = $site->custom_options;
                    }

                    return collect([
                        "id" => $question->id,
                        "enabled" => $enabled,
                        "sort_order" => $site->sort_order,
                        "service_id" => $question->service_id,
                        "name" => $question->name,
                        "description" => $question->description,
                        "slug" => $question->slug,
                        "options" => $options,
                        "conditional_logic" => $question->conditional_logic,
                        "type" => $question->type,
                    ]);
                })
                ->filter()
                ->sortBy('sort_order')
                ->values();

            // $questionMaps = QuestionSite::with('question')
            //     ->where('service_id', $bookingItem->service_id)
            //     ->get()
            //     ->map(function ($question) {
            //         if ($question->question->type != "indemnity") {
            //             return null;
            //         }
            //         return collect([
            //             "id" => $question->id,
            //             "enabled" => $question->enabled,
            //             "sort_order" => $question->sort_order,
            //             "question_id" => $question->question_id,
            //             "service_id" => $question->service_id,
            //             "name" => $question->question->name,
            //             "description" => $question->question->description,
            //             "slug" => $question->question->slug,
            //             "options" => $question->question->options,
            //             "conditional_logic" => $question->question->conditional_logic,
            //             "type" => $question->question->type,
            //         ]);
            //     });



            $answers = QuestionAnswer::where('booking_item_id', $bookingItem->id)->get();

            $formatted = null;

            if ($bookingItem) {
                try {
                    $price = $bookingItem->booking_fee->tot_amount;
                    $paid = $bookingItem->booking_fee->tot_paid;
                    $due = $price - $paid;

                    // $customers = $bookingItem->paxWithCustomers();
                    $customers = $bookingItem->paxWithCustomers(preferManifestType: isset($indemnityDocument['version']));
                    $logCheckinDiagnostics = (bool) config('diagnostics.checkin_logging_enabled', false);

                    $customers = $customers->map(function ($customer) use ($questions, $answers, $logCheckinDiagnostics) {
                        if ($logCheckinDiagnostics) {
                            Log::info('customer1', (array) $customer);
                        }

                        // Convert to object
                        $real = $customer;

                        $customer = (object) $customer;
                        //$questions = (object) $questions;

                        // Manifest
                        $manifest = CustomerManifest::where('booking_item_id', $customer->booking_item_id)
                            ->where('customer_id', $customer->customer_id)
                            ->first();

                        if ($logCheckinDiagnostics) {
                            Log::info('customer2', (array) $customer);
                        }
                        // $manifest = $manifest->toArray();
                        // dd($manifest);

                        // Questionnaire
                        $questionnaire = $questions->map(function ($q) use ($answers, $customer, $logCheckinDiagnostics) {
                            // dd($q['id']);
                            $existing = $answers->first(function ($a) use ($customer, $q) {
                                return $a->customer_id == $customer->customer_id &&
                                    $a->question_id == $q['id'];
                            });

                            $valueFromCustomer = $q['slug'] === 'parent_id'
                                ? ($customer->guardian_name ?? null)
                                : ($customer->{$q['slug']} ?? null);

                            if ($valueFromCustomer !== null) {

                                // update existing
                                if ($existing) {
                                    $existing->answer = $valueFromCustomer;
                                    $existing->save();
                                }
                                // create new answer
                                else {
                                    QuestionAnswer::create([
                                        'booking_item_id' => $customer->booking_item_id,
                                        'customer_id'     => $customer->customer_id,
                                        'question_id'     => $q['id'],
                                        'answer'          => $valueFromCustomer,
                                    ]);
                                }
                            }
                            //dd($q);
                            // $other = $questionMaps->firstWhere('slug', $q->slug);
                            $output =  [
                                'question_id' => $q['id'],
                                'slug' => $q['slug'],
                                'name' => $q['name'],
                                'type' => $q['type'],
                                'options' => $q['options'],
                                'sort_order' => $q['sort_order'],
                                'enabled' => $q['enabled'],
                                'conditional_logic' => $q['conditional_logic'],
                                'description' => $q['description'],
                                'answer' => $existing ? $existing->answer : $valueFromCustomer,
                            ];
                            if ($logCheckinDiagnostics) {
                                Log::info('customer4', (array) $output);
                            }
                            return $output;
                        });
                        //dd($questionnaire);
                        if ($logCheckinDiagnostics) {
                            Log::info('customer4', (array) $customer);
                        }
                        // return array_merge(
                        //     $real,
                        //     // $pivot,
                        //     $manifest,
                        //     $questionnaire
                        // );
                        return [
                            'customer' => $customer,
                            'manifest' => $manifest,
                            'questionnaire' => $questionnaire
                        ];
                    });
                    $formatted = collect([
                        'id' => $bookingItem->booking->id,
                        'booking_item_id' => $bookingItem->id,
                        'service_id' => $bookingItem->service_id,
                        'service_name' => $bookingItem->service->name,
                        'reference' => $bookingItem->booking->reference,
                        'lead_name' => $bookingItem->booking->lead_name,
                        'lead_id' => $bookingItem->booking->customer_id,
                        'customers' => $customers,
                    ]);
                } catch (\Throwable $e) {
                    Log::error('Booking', [
                        'message' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                        'input' => $bookingItem,
                    ]);
                }
            }
            // dd($formatted);
            $leadGuides = User::with('roles:id,name')
                ->whereHas('roles', function ($query) {
                    $query->whereIn('id', [5]);
                })
                ->when($bookingItem->booking->team_id, function ($query, $teamId) {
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
            $safetyGuides = User::with('roles:id,name')
                ->whereHas('roles', function ($query) {
                    $query->whereIn('id', [6]);
                })
                ->when($bookingItem->booking->team_id, function ($query, $teamId) {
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

            $typeGroups = TypeGroup::select('id', 'name')->get();
            $ageGroups = collect(Questionnaire::AGES);
            $typeGender = collect(Questionnaire::GENDERS);
            $documents = collect(Questionnaire::DOCUMENTS);
            $typeConfirmation = TypeConfirmation::whereIn('id', [1, 2])->select('id', 'name')->get();
            $typeReferral = TypeReferral::select('id', 'name')->get();
            $team = Team::select('id', 'name', 'description', 'color')->with('file_image', 'file_logo')->find($bookingItem->team_id);
            $settings = LookupItem::settingsForTeam($bookingItem->booking->team_id ?? $bookingItem->team_id);

            //dd($questions);
            //$bookingId = request()->route('bookingId');
            // dd($formatted);
            return Inertia::render('Questionnaire', [
                'booking' => $bookingItem->booking,
                'bookingItem' => $bookingItem,
                'leadGuides' => $leadGuides,
                'safetyGuides' => $safetyGuides,
                'typeGroups' => $typeGroups,
                'ageGroups' => $ageGroups,
                'typeGender' => $typeGender,
                'documents' => $documents,
                'typeReferral' => $typeReferral,
                'typeConfirmation' => $typeConfirmation,
                'questions' => $questions,
                'indemnityDocument' => $indemnityDocument,
                'canSendIndemnityEmail' => app(EmailDispatchService::class)->canSendAutomatic($bookingItem->booking->team_id ?? $bookingItem->team_id, EmailDispatchService::SETTING_AUTO_QUESTIONNAIRE),
                'forceAdultGuardianSelection' => $settings['force_adult_guardian_selection'] ?? false,
                'team' => $team,
                'bookings' => $formatted,
            ]);
        } catch (InvalidSignatureException $e) {
            $bookingItemId = $request->query('booking_item_id');
            $activityDate = null;
            $activityOver = false;

            if ($bookingItemId) {
                $bookingItem = BookingItem::with('booking_inventory')->find($bookingItemId);
                $activityDate = optional($bookingItem?->booking_inventory)->date;
                if ($activityDate) {
                    $activityOver = Carbon::parse($activityDate)->endOfDay()->isPast();
                }
            }

            $message = $activityOver
                ? 'This check-in link has expired and the activity has already passed.'
                : 'This check-in link has expired. Please contact your booking agent for a new link.';

            return Inertia::render('Front/BookingQuestionnaire/Expired', [
                'message' => $message,
                'activityDate' => $activityDate,
                'activityOver' => $activityOver,
            ]);
        }
    }

    public function UpdateCustomerManifest(UpdateCustomerManifestRequest $request)
    {
        $validated = $request->validate([
            'customer_manifests' => 'required|array',
        ]);
        $details = $validated['customer_manifests'];
        $bookingItemForLink = null;
        //dd($details);
        $customerId = null;
        $customerReference = null;
        foreach ($details as $detail) {

            $bookingItem  = BookingItem::with('booking')->find($detail['booking_item_id']);

            if ($detail['type'] == 'child' && $detail['parent_id'] == null) {
                $detail['parent_id'] = $bookingItem->booking->customer_id;
            }
            $guardianName = trim((string) ($detail['guardian_name'] ?? '')) ?: null;
            if (!$guardianName && is_numeric($detail['parent_id'] ?? null)) {
                $guardianName = Customer::whereKey((int) $detail['parent_id'])->value('full_name') ?: null;
            }

            $customer = Customer::updateOrCreate(
                [
                    'id' => $detail['customer_id'],
                ],
                [
                    'full_name' => $detail['full_name'],
                    'email_address' => $detail['email_address'],
                    'contact_number' => $detail['contact_number'],
                    'age' => $detail['age'],
                    'parent_id' => $detail['parent_id'],
                ]
            );


            // dd($bookingItem);
            $pivotData = [];
            $pivotData[$customer->id] = [
                'team_id' => $bookingItem->booking->team_id,
                'is_lead' => $detail['is_lead'],

            ];

            // Sync with pivot data
            $bookingItem->customers()->syncWithoutDetaching($pivotData);

            CustomerManifest::updateOrCreate(
                [
                    'customer_id' => $customer->id,
                    'booking_item_id' => $detail['booking_item_id'],
                ],
                [
                    'position' => $detail['position'],
                    'notes' => $detail['notes'],
                    'is_indemnity' => $detail['is_indemnity'],
                    'type' => $detail['type'],
                    'guardian_name' => $detail['type'] === 'child' ? $guardianName : null,
                    'team_id' => $bookingItem->booking->team_id,
                ]
            );
            // if ($detail['discount_id'] != null) {
            //     CustomerDiscount::updateOrCreate(
            //         [
            //             'customer_id' => $customer->id,
            //             'booking_discount_item_id' => $detail['discount_id'],
            //         ]
            //     );
            // }
            if ($detail['index'] == 1) {
                $customerId = $customer->id;
                $customerReference = $bookingItem->booking->reference;
                $bookingItemForLink = $bookingItem;
            }
        }

        $expiresAt = $this->resolveCheckinExpiry($bookingItemForLink ?? null);
        if (!$expiresAt) {
            return Inertia::render('Front/BookingQuestionnaire/Expired', [
                'message' => 'Activity start time is not set. Please contact your booking agent to confirm activity start time.',
                'activityDate' => $bookingItemForLink?->booking_inventory?->getRawOriginal('date'),
                'activityOver' => false,
            ]);
        }

        $params = array_filter([
            'reference' => $customerReference,
            'customer' => $customerId,
            'booking_item_id' => $bookingItemForLink?->id,
        ], static fn ($value) => $value !== null && $value !== '');

        $url = URL::temporarySignedRoute(
            'front.booking-questionnaire.checkin',
            $expiresAt,
            $params
        );

        return Inertia::location($url);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {

        $manifests = $request->all();
        // dd($manifests['customer_manifests']);
        $manifestRows = collect($manifests['customer_manifests'] ?? []);
        $selectedCustomerId = $manifests['selected_customer_id'] ?? null;
        $selectedBookingItemId = $manifests['selected_booking_item_id'] ?? null;

        if ($selectedCustomerId && $selectedBookingItemId) {
            $validated = $manifestRows->first(function ($manifest) use ($selectedCustomerId, $selectedBookingItemId) {
                return (string) ($manifest['customer_id'] ?? '') === (string) $selectedCustomerId
                    && (string) ($manifest['booking_item_id'] ?? '') === (string) $selectedBookingItemId;
            });
        }

        if (!isset($validated)) {
            $selectedRows = $manifestRows
                ->filter(fn($manifest) => isset($manifest['index']) && (int) $manifest['index'] === 1)
                ->values();

            if ($selectedRows->count() > 1) {
                Log::warning('Booking questionnaire submitted with multiple selected manifests.', [
                    'booking_item_ids' => $selectedRows->pluck('booking_item_id')->all(),
                    'customer_ids' => $selectedRows->pluck('customer_id')->all(),
                ]);
            }

            $validated = $selectedRows->last();
        }

        if (!isset($validated)) {
            throw ValidationException::withMessages([
                'customer_manifests' => 'Please select a guest and complete the indemnity before submitting.',
            ]);
        }

        if (!in_array($validated['is_agree'] ?? null, [true, 1, '1', 'true', 'on'], true)) {
            throw ValidationException::withMessages([
                'is_agree' => 'You must agree to the indemnity terms before submitting.',
            ]);
        }
        $sendIndemnityEmail = filter_var($manifests['send_indemnity_email'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $signingPlace = trim((string) ($manifests['signing_place'] ?? ''));
        if ($sendIndemnityEmail && blank($validated['email_address'] ?? null)) {
            throw ValidationException::withMessages([
                'send_indemnity_email' => 'An email address is required to send a copy of the signed indemnity PDF.',
            ]);
        }
        $settingsBookingItem = BookingItem::with('booking')->find($validated['booking_item_id'] ?? null);
        $teamId = $settingsBookingItem?->booking?->team_id ?? $settingsBookingItem?->team_id;
        $questionnaireSettings = LookupItem::settingsForTeam($teamId);
        $forceAdultGuardianSelection = (bool) ($questionnaireSettings['force_adult_guardian_selection'] ?? false);
        $isKarkloof = KarkloofIndemnity::appliesTo($teamId ? (int) $teamId : null);
        $viewMeta = [];
        $document = null;

        if ($isKarkloof || isset($manifests['indemnity_version'])) {
            $document = IndemnityDocumentService::documentForTeam($teamId ? (int) $teamId : null);
            $viewMeta = $this->indemnityViewMeta($request, (int) $settingsBookingItem?->id);
            if (!$isKarkloof || ($manifests['indemnity_version'] ?? null) !== $document['version']
                || ($viewMeta['document_version'] ?? null) !== $document['version']
                || (isset($viewMeta['expires']) && now()->timestamp >= $viewMeta['expires'])) {
                throw ValidationException::withMessages(['indemnity_version' => 'Reopen your check-in link and review the current indemnity before signing.']);
            }
        }

        try {
            $stored = DB::transaction(function () use ($validated, $forceAdultGuardianSelection, $isKarkloof, $document, $viewMeta, $sendIndemnityEmail, $signingPlace) {
                $bookingItem = $isKarkloof
                    ? BookingItem::query()->lockForUpdate()->findOrFail($validated['booking_item_id'])
                    : BookingItem::find($validated['booking_item_id']);
                $booking = Booking::find($bookingItem->booking_id);
                $customer = Customer::find($validated['customer_id']);
                $parentCustomerId = is_numeric($validated['parent_id'] ?? null)
                    ? (int) $validated['parent_id']
                    : null;
                $guardianName = trim((string) ($validated['guardian_name'] ?? '')) ?: null;
                if ($forceAdultGuardianSelection && $parentCustomerId) {
                    $guardianName = Customer::whereKey($parentCustomerId)->value('full_name') ?: $guardianName;
                }

                $declarations = [];
                $signatureBytes = null;
                $signatureFilename = null;
                $bookedGuestType = null;
                if ($isKarkloof) {
                    $participant = $customer
                        ? $bookingItem->customers()->whereKey($customer->id)->first()
                        : null;
                    if (!empty($validated['customer_id']) && !$participant) {
                        throw ValidationException::withMessages(['customer_manifests' => 'This guest does not belong to this activity.']);
                    }
                    $existingManifest = $participant ? $bookingItem->customer_manifests()
                        ->where('customer_id', $participant->id)->first() : null;
                    if ($existingManifest?->is_indemnity) {
                        throw ValidationException::withMessages(['customer_manifests' => 'This guest has already signed the indemnity. Reopen check-in to select another guest.']);
                    }

                    $bookedGuestType = $existingManifest?->type ?? (filled($participant?->parent_id) || ($validated['type'] ?? null) === 'child' ? 'child' : 'adult');
                    $minor = $bookedGuestType === 'child'
                        || (string) ($validated['age_id'] ?? '') === '1';
                    if ($minor) {
                        if ($forceAdultGuardianSelection) {
                            $adult = $parentCustomerId && $parentCustomerId !== (int) $participant?->id
                                ? $bookingItem->customers()->whereKey($parentCustomerId)->first()
                                : null;
                            $adultIsChild = $adult && $bookingItem->customer_manifests()
                                ->where('customer_id', $adult->id)->where('type', 'child')->exists();
                            $guardianName = $adult && !$adultIsChild && !$adult->parent_id && (string) $adult->age !== '1'
                                ? $adult->full_name : null;
                        }
                    }
                    $declarations = KarkloofIndemnity::declarations($validated, $minor, $minor ? $guardianName : null);
                    $signature = $validated['signature'] ?? null;
                    $prefix = 'data:image/png;base64,';
                    if (is_string($signature) && str_starts_with($signature, $prefix) && strlen($signature) <= 2_000_000) {
                        $signatureBytes = base64_decode(substr($signature, strlen($prefix)), true);
                    }
                    if (!$signatureBytes || !str_starts_with($signatureBytes, "\x89PNG\r\n\x1a\n")) {
                        throw ValidationException::withMessages(['signature' => 'Please draw and save your signature before submitting.']);
                    }
                }

                if (!$customer) {
                    if (empty($validated['full_name'])) {
                        throw new \Exception('Customer not found and full name is missing.');
                    }

                    $customer = Customer::create([
                        'full_name' => $validated['full_name'],
                        'email_address' => $validated['email_address'] ?? null,
                        'contact_number' => $validated['contact_number'] ?? null,
                        'age' => $validated['age_id'] ?? null,
                        'parent_id' => $forceAdultGuardianSelection ? $parentCustomerId : null,
                        'team_id' => $booking->team_id ?? null,
                    ]);

                    $bookingItem->customers()->syncWithoutDetaching([
                        $customer->id => [
                            'team_id' => $booking->team_id,
                            'is_lead' => (int) ($validated['is_lead'] ?? 0),
                        ],
                    ]);

                    $validated['customer_id'] = $customer->id;
                } else {
                    $customerUpdates = [
                        'full_name' => $validated['full_name'],
                        'email_address' => $validated['email_address'],
                        'age' => $validated['age_id'],
                    ];
                    if ($forceAdultGuardianSelection) {
                        $customerUpdates['parent_id'] = $parentCustomerId;
                    }
                    $customer->update($customerUpdates);
                }
                //dd('here');

                // $is_minor = $validated['is_minor'] ?? null;
                // $children = $validated['children'] ?? null;
                // if ($is_minor == 1 && $children != null) {

                //     $validated['children'] = collect($validated['children']);
                //     $validated['children']->each(function ($child) use ($customer) {
                //         $child['parent_id'] = $customer->id;
                //         $child['full_name'] = $child['child_name'];
                //         $child['age'] = $child['child_age'];
                //         Customer::create($child);
                //     });
                // }

                // $questionaire_answers = QuestionnaireAnswer::create([
                //     'questionnaire_id' => $validated['questionnaire_id'],
                //     'questionnaire_field_id' => $validated['questionnaire_field_id'],
                //     'customer_id' => $validated['customer_id'],
                //     'value' => $validated['value'],
                //     'team_id' => $validated['team_id'],
                // ]);
                $serviceId = $bookingItem->service_id;
                $seasonId = $bookingItem->season_id;
                if ($seasonId && !QuestionSite::where('service_id', $serviceId)->where('season_id', $seasonId)->exists()) {
                    $season = Season::find($seasonId);
                    if ($season) {
                        app(QuestionnaireSeeder::class)->seedForSeason($season);
                    }
                }

            $questions = Question::where('is_visible', true)
                ->whereHas('question_sites', function ($q) use ($serviceId, $seasonId) {
                    $q->where('service_id', $serviceId)
                        ->where('season_id', $seasonId);
                })
                ->with(['question_sites' => function ($q) use ($serviceId, $seasonId) {
                    $q->where('service_id', $serviceId)
                        ->where('season_id', $seasonId);
                }])
                ->where('type', 'indemnity')
                ->get()
                ->filter(function ($question) {
                    $site = $question->question_sites->first();
                    if (!$site) {
                        return false;
                    }

                    return $question->is_disabled ? true : (bool) $site->enabled;
                })
                ->values();

                $enabledSlugs = $questions->pluck('slug');
                $isBlank = fn($value) => $value === null || $value === '';
                $requiredErrors = [];

                if ($enabledSlugs->contains('medical_id') && $isBlank($validated['medical_id'] ?? null)) {
                    $requiredErrors['medical_id'] = 'Please answer the medical condition question.';
                }
                if (($validated['medical_id'] ?? null) == 1 && empty(trim((string) ($validated['medical_detail'] ?? '')))) {
                    $requiredErrors['medical_detail'] = 'Please provide medical condition details.';
                }
                if ($enabledSlugs->contains('is_fit') && $isBlank($validated['is_fit'] ?? null)) {
                    $requiredErrors['is_fit'] = 'Please answer the fitness question.';
                }
                if ($enabledSlugs->contains('pregnant') && (string) ($validated['gender'] ?? '') === '2' && (string) ($validated['pregnant'] ?? '') === '1') {
                    $requiredErrors['pregnant'] = 'This activity cannot proceed for guests who are pregnant. Please urgently discuss this with staff before proceeding with the questionnaire.';
                }
                if ($enabledSlugs->contains('is_fit') && (string) ($validated['is_fit'] ?? '') === '2') {
                    $requiredErrors['is_fit'] = 'This activity cannot proceed if you are not fit enough to walk 1km in steep terrain. Please urgently discuss this with staff before proceeding with the questionnaire.';
                }
                $isMinorParticipant = $isKarkloof
                    ? $declarations['signer_authority'] !== null
                    : (($validated['type'] ?? null) === 'child' || (string) ($validated['age_id'] ?? '') === '1');
                if ($enabledSlugs->contains('parent_id') && $isMinorParticipant) {
                    $guardianValue = $forceAdultGuardianSelection
                        ? ($validated['parent_id'] ?? null)
                        : ($validated['guardian_name'] ?? null);

                    if ($isBlank($guardianValue)) {
                        $requiredErrors['parent_id'] = 'Please enter the parent or guardian full name.';
                    }
                }

                if (!empty($requiredErrors)) {
                    throw ValidationException::withMessages($requiredErrors);
                }

                foreach ($validated as $key => $value) {

                    $q = $questions->firstWhere('slug', $key);
                    if (!$q) continue;
                    if ($key == 'signature') {
                        $value = null;
                    };
                    if ($key === 'parent_id') {
                        $value = $guardianName;
                    }
                    QuestionAnswer::updateOrCreate(
                        [
                            'booking_item_id' => $validated['booking_item_id'],
                            'customer_id'     => $validated['customer_id'],
                            'question_id'     => $q->id,
                        ],
                        [
                            'answer'          => $value,
                        ]
                    );
                }
                if ($guardianName !== null) {
                    $guardianQuestion = $questions->firstWhere('slug', 'parent_id');
                    if ($guardianQuestion) {
                        QuestionAnswer::updateOrCreate(
                            [
                                'booking_item_id' => $validated['booking_item_id'],
                                'customer_id'     => $validated['customer_id'],
                                'question_id'     => $guardianQuestion->id,
                            ],
                            [
                                'answer' => $guardianName,
                            ]
                        );
                    }
                }


                // $bookingQuestionnaire = BookingQuestionnaire::updateOrCreate(
                //     [
                //         'booking_item_id' => $bookingItem->id,
                //         'customer_id' => $customer->id,
                //     ],
                //     [
                //         'guide_id' => $validated['lead_guide_id'] ?? null,
                //         'safety_guide_id' => $validated['safety_guide_id'] ?? null,
                //         'type_group_id' => $validated['type_group_id'] ?? null,
                //         'signature' => null,
                //         'age' => $validated['age'] ?? null,
                //         'type_referral' => $validated['referral_id'] ?? null,
                //         'country_id' => $validated['country_id'] ?? null,
                //         'province_id' => $validated['province_id'] ?? null,
                //         'is_medical' => $validated['medical_detail'] != "" ? 1 : 0,
                //         'medical_detail' => $validated['medical_detail'] ?? null,
                //         'is_fit' => $validated['is_fit'] ?? null,
                //         'is_minor' => $validated['is_minor'] ?? null,
                //         'is_agree' => $validated['is_agree'] ?? null,
                //         'helmet_size' => $validated['helmet_size'] ?? null,
                //         'children' => $validated['children'] ?? null,
                //         'gender_id' => $validated['gender_id'] ?? null,
                //         'recieve_invite' => $validated['recieve_invite'] ?? null,
                //         'pully_number' => $validated['pully_number'] ?? null,
                //     ]
                // );
                $customerManifest = CustomerManifest::updateOrCreate(
                    [
                        'customer_id' => $validated['customer_id'],
                        'booking_item_id' => $validated['booking_item_id'],
                    ],
                    [
                        'is_indemnity' => 1,
                        ...($isKarkloof ? ['type' => $bookedGuestType] : []),
                        'guardian_name' => $isMinorParticipant ? $guardianName : null,
                        'team_id' => $bookingItem?->booking?->team_id ?? $bookingItem?->team_id ?? $validated['team_id'] ?? null,
                    ]
                );


                // Optionally save the signature as a file
                if (!empty($validated['signature'])) {
                    // $questionAnswerSignature = QuestionAnswer::where('booking_item_id', $validated['booking_item_id'],)
                    //     ->where('customer_id', $validated['customer_id'])
                    //     ->whereIsNull('signature')
                    //     ->first();
                    $image = str_replace('data:image/png;base64,', '', $validated['signature']);
                    $image = str_replace(' ', '+', $image);
                    $filename = 'signature_' . ($isKarkloof ? Str::uuid() : time()) . '.png';
                    if (!Storage::disk('public')->put("signatures/{$filename}", $signatureBytes ?? base64_decode($image)) && $isKarkloof) {
                        throw new \RuntimeException('Could not save the Karkloof indemnity signature.');
                    }
                    $signatureFilename = $filename;

                    $signatureTypeFileId = TypeFile::where('name', 'signature')->value('id');
                    if (!$signatureTypeFileId) {
                        Log::warning('Signature type_file_id missing; saving file without type reference.', [
                            'booking_item_id' => $validated['booking_item_id'] ?? null,
                            'customer_id' => $validated['customer_id'] ?? null,
                            'team_id' => $bookingItem->team_id ?? null,
                        ]);
                    }

                    File::create([
                        'team_id' => $bookingItem->team_id,
                        'table_name' => 'customers',
                        'table_row_id' => $validated['customer_id'],
                        'file_name' => $filename,
                        'file_type' => 'image/png',
                        'type_file_id' => $signatureTypeFileId,
                        'path' => "signatures/{$filename}",
                    ]);

                    $q = $questions->firstWhere('slug', 'signature');
                    if ($q || !$isKarkloof) {
                        QuestionAnswer::updateOrCreate(
                            [
                                'booking_item_id' => $validated['booking_item_id'],
                                'customer_id'     => $validated['customer_id'],
                                'question_id'     => $q->id,
                            ],
                            ['answer' => $filename]
                        );
                    }
                }
                if ((string) ($validated['medical_id'] ?? '') === '1') {
                    $alert = Alert::create([
                        'alert_text' => $this->checkInAlertText('Medical Condition', $customer, $booking),
                        'alert_link' => route('admin.bookings.add', $booking->id, false),
                        'type_alert_id' => 5,
                        'team_id' => $booking->team_id,
                        'booking_id' => $booking->id,
                        'booking_item_id' => $bookingItem->id,
                        'customer_id' => $customer->id,
                        'customer_manifest_id' => $customerManifest->id,
                    ]);
                    $users = User::where('team_id', $booking->team_id)
                        ->whereHas('roles', function ($query) {
                            $query->whereIn('name', ['Manager', 'Consultant']);
                        })
                        ->with('roles')
                        ->get();
                    foreach ($users as $user) {
                        $user->alerts()->attach($alert->id); // ✅ attach by ID
                    }
                }
                if ((string) ($validated['is_fit'] ?? '') === '2') {
                    $alert = Alert::create([
                        'alert_text' => $this->checkInAlertText('Not Fit', $customer, $booking),
                        'alert_link' => route('admin.bookings.add', $booking->id, false),
                        'type_alert_id' => 7,
                        'team_id' => $booking->team_id,
                        'booking_id' => $booking->id,
                        'booking_item_id' => $bookingItem->id,
                        'customer_id' => $customer->id,
                        'customer_manifest_id' => $customerManifest->id,
                    ]);
                    $users = User::where('team_id', $booking->team_id)
                        ->whereHas('roles', function ($query) {
                            $query->whereIn('name', ['Manager', 'Consultant']);
                        })
                        ->with('roles')
                        ->get();
                    foreach ($users as $user) {
                        $user->alerts()->attach($alert->id); // ✅ attach by ID
                    }
                }
                if ((string) ($validated['is_agree'] ?? '') === '2') {
                    $alert = Alert::create([
                        'alert_text' => $this->checkInAlertText('Terms Not Agreed', $customer, $booking),
                        'alert_link' => route('admin.bookings.add', $booking->id, false),
                        'type_alert_id' => 8,
                        'team_id' => $booking->team_id,
                        'booking_id' => $booking->id,
                        'booking_item_id' => $bookingItem->id,
                        'customer_id' => $customer->id,
                        'customer_manifest_id' => $customerManifest->id,
                    ]);
                    $users = User::where('team_id', $booking->team_id)
                        ->whereHas('roles', function ($query) {
                            $query->whereIn('name', ['Manager', 'Consultant']);
                        })
                        ->with('roles')
                        ->get();
                    foreach ($users as $user) {
                        $user->alerts()->attach($alert->id); // ✅ attach by ID
                    }
                }
                if ((string) ($validated['pregnant'] ?? '') === '1') {
                    $alert = Alert::create([
                        'alert_text' => $this->checkInAlertText('Pregnancy', $customer, $booking),
                        'alert_link' => route('admin.bookings.add', $booking->id, false),
                        'type_alert_id' => 11,
                        'team_id' => $booking->team_id,
                        'booking_id' => $booking->id,
                        'booking_item_id' => $bookingItem->id,
                        'customer_id' => $customer->id,
                        'customer_manifest_id' => $customerManifest->id,
                    ]);
                    $users = User::where('team_id', $booking->team_id)
                        ->whereHas('roles', function ($query) {
                            $query->whereIn('name', ['Manager', 'Consultant']);
                        })
                        ->with('roles')
                        ->get();
                    foreach ($users as $user) {
                        $user->alerts()->attach($alert->id); // attach by ID
                    }
                }

                if (false) {
                    $questionAnswer = QuestionAnswer::where('booking_item_id', $customer->booking_item_id)->where('customer_id', $customer->customer_id)->get();
                    // $bookingQuestionnaire->load('booking_item', 'booking_item.booking', 'customer', 'gender', 'province', 'country', 'continent');
                    $guide = User::find($validated['lead_guide_id']);
                    $safetyGuide = User::find($validated['safety_guide_id']);
                    $customer = Customer::find($validated['customer_id']);
                    $service = Service::with('team')->find($bookingItem?->service_id);

                    $clients = collect([
                        [
                            'sign_date'      => $questionAnswer->created_at ?? '',
                            'id_number'      => $questionAnswer->id_number ?? '',
                            'full_name'      => $questionAnswer?->full_name ?? '',
                            'age'            => $questionAnswer?->age_id ?? '',
                            'phone'          => $customer?->contact_number ?? '',
                            'email'          => $customer?->email_address ?? '',
                            'gender'         => $questionAnswer->gender?->name ?? '',
                            'country'        => $questionAnswer->country?->name ?? '',
                            'province'       => $questionAnswer->province?->name ?? '',
                            'is_medical'     => $questionAnswer->is_medical ? 'Yes' : 'No',
                            'medical_detail' => $questionAnswer->medical_detail ?? '',
                            'is_fit'         => $questionAnswer->is_fit ? 'Yes' : 'No',
                            'is_minor'       => $questionAnswer->is_minor ? 'Yes' : 'No',
                            'signature'      => $questionAnswer->signature
                                ? public_path("storage/signatures/{$questionAnswer->signature}")
                                : null,
                        ],
                    ]);

                    $year = now()->format('Y');

                    $pdf = Pdf::loadView(
                        count($clients) > 1 ? 'pdfs.indemnity-multi' : 'pdfs.indemnity-single',
                        compact('booking', 'clients', 'service', 'year')
                    );

                    $filename = 'indemnities/indemnity-' . $booking->reference . '.pdf';
                    Storage::disk('public')->put($filename, $pdf->output());
                    File::create([
                        'team_id'      => $booking->team_id,
                        'table_name'   => 'question_answers',
                        'table_row_id' => $questionAnswer->id,
                        'file_name'    => $booking->reference . '.pdf',
                        'file_type'    => "application/pdf",
                        'type_file_id' => 5,
                        'path'         => $filename,
                        'booking_id'   => $booking->id,
                    ]);

                    $subject = "Indemnity Form - {$booking->reference}";
                    $recipient = $customer->email_address;


                    $content = "
                        <p>Hello {$customer->full_name},</p>
                        <p>Your indemnity form is attached.</p>
                        <p>Thank you for choosing Canopy Tours.</p>
                        <p>Your booking reference is {$booking->reference}.</p>
                        <p>Please Contact us if you have any questions.</p>";
                    $attachments = [
                        [
                            'data' => $pdf->output(),
                            'name' => "indemnity-{$booking->reference}.pdf",
                            'mime' => 'application/pdf',
                        ],
                    ];

                    $shouldSendQuestionnaireEmail = app(EmailDispatchService::class)
                        ->canSendAutomatic($service->team->id, EmailDispatchService::SETTING_AUTO_QUESTIONNAIRE);

                    if ($shouldSendQuestionnaireEmail) {
                        Email::create([
                            'sender'         => config('mail.from.address'),
                            'receiver'       => $recipient,
                            'subject'        => $subject,
                            'body'           => strip_tags($content), // or a summary
                            'attachment_path' => $filename,
                            'sent'           => true,
                            'sent_at'        => now(),
                            'user_id'        => null,
                            'auditable_type' => 'App\Models\CustomerManifest',
                            'auditable_id'   => $customerManifest->id,
                            'team_id'        => $service->team->id,
                        ]);

                        Mail::to($recipient)->send(new CheckInMail([
                            'subject' => $subject,
                            'content' => $content,
                        ], $attachments));
                    }
                }

                if ($isKarkloof) {
                    app(IndemnityDocumentService::class)->generateForManifest(
                        $customerManifest, $viewMeta, $sendIndemnityEmail, $signingPlace, $document, $declarations, $signatureFilename
                    );
                    if ($declarations['photo_video_consent'] === 'no') {
                        $this->createPhotoVideoDeclinedAlert($booking, $bookingItem, $customer, $customerManifest);
                    }
                }

                return [
                    'booking' => $booking,
                    'booking_item_id' => $bookingItem->id,
                    'customer_id' => $customer->id,
                    'customer_manifest_id' => $customerManifest->id,
                ];
            });
            $booking = $stored['booking'];
            $viewMeta = $this->indemnityViewMeta($request, (int) $stored['booking_item_id'], (int) $stored['customer_id']);
            $manifest = CustomerManifest::with([
                'customer',
                'booking_item.booking',
                'booking_item.service.team',
                'booking_item.booking_inventory.inventory_time_slot',
            ])->find($stored['customer_manifest_id']);
            if ($manifest && !$isKarkloof) {
                app(IndemnityDocumentService::class)->generateForManifest($manifest, $viewMeta, $sendIndemnityEmail, $signingPlace);
            }

            $bookingItemId = collect($manifests['customer_manifests'] ?? [])->first()['booking_item_id'] ?? null;
            $bookingItem = $bookingItemId
                ? BookingItem::with(['booking', 'booking_inventory', 'customer_manifests'])->find($bookingItemId)
                : null;

            if ($bookingItem) {
                if (($manifests['return_to'] ?? null) === 'kiosk') {
                    return Inertia::location(route('admin.checkins.kiosk', [
                        'date' => $bookingItem->booking_inventory?->getRawOriginal('date'),
                    ]));
                }

                $expectedCount = (int) ($bookingItem->pax_adults ?? 0) + (int) ($bookingItem->pax_children ?? 0);
                $completedCount = $bookingItem->customer_manifests()
                    ->where('is_indemnity', 1)
                    ->count();

                $params = [
                    'booking_item_id' => $bookingItem->id,
                    'reference' => $bookingItem->booking?->reference,
                ];
                if ($expectedCount > 0 && $completedCount >= $expectedCount) {
                    $params['complete'] = 1;
                }

                $expiresAt = $this->resolveCheckinExpiry($bookingItem);
                if (!$expiresAt) {
                    return Inertia::render('Front/BookingQuestionnaire/Expired', [
                        'message' => 'Activity start time is not set. Please contact your booking agent to confirm activity start time.',
                        'activityDate' => $bookingItem?->booking_inventory?->getRawOriginal('date'),
                        'activityOver' => false,
                    ]);
                }

                $url = URL::temporarySignedRoute(
                    'front.booking-questionnaire.checkin',
                    $expiresAt,
                    $params
                );

                return Inertia::location($url);
            }

            return redirect()->route('booking-questionnaire.index');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Log the full error for debugging
            Log::error('Booking Questionnaire failed and rolled back', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'input' => $isKarkloof ? ['booking_item_id' => $validated['booking_item_id'] ?? null] : $validated,
            ]);
            return back()->withInput()->with([
                'error' => 'Something went wrong while saving your booking. Please try again.',
            ]);
        }
    }
    /**
     * Show the form for creating a new resource.
     */
    public function checkinDynamic(Request $request)
    {
        try {
            $bookingItem = BookingItem::with([
                'booking',
                'service',
                'customers' => function ($q) use ($request) {
                    $q->where('customers.id', $request->customer);
                },
                'customer_manifests',
            ])
                ->whereHas('booking', function ($q) use ($request) {
                    $q->where('reference', $request->reference);
                })
                ->whereHas('customers', function ($q) use ($request) {
                    $q->where('customers.id', $request->customer);
                })
                ->first();
            // dd($request->all());
            $user = auth()->user();
            $customerId = $request->customer ?? null; // your passed in customer ID

            if (!$bookingItem) {
                return response()->json([
                    'success' => false,
                    'error' => 'Booking not found',
                ], 200);
            }

            $questionnaire = Questionnaire::where('service_id', $bookingItem->service_id)
                ->where('season_id', $bookingItem->season_id)
                ->first();
            if (!$questionnaire && $bookingItem->season_id) {
                $season = Season::find($bookingItem->season_id);
                if ($season) {
                    app(QuestionnaireSeeder::class)->seedForSeason($season);
                }
            }
            //$booking = Booking::findOrFail($booking->id);


            // $bookingItem = BookingItem::where('booking_id', $booking->id)->first();
            // $bookingItem->load([
            //     'service',
            //     'season',
            //     'inventory',
            //     //'customers',  :id,name,email,contact_number
            //     //'customer_manifests',  :id,position,notes,is_indemnity,customer_id,booking_id\
            //     'booking_infos', // :id,booking_id,type_location_id,location,time,created_at,updated_at,deleted_at
            //     //'customers.booking_questionnaire',  :id,booking_id,customer_id,guide_id,safety_guide_id,type_group_id,fullname,email,signature,birth_date,type_referral,country_id,province_id,is_medical,medical_detail,is_fit,is_agree
            //     'booking_detail', //:id,booking_id ,start_time,end_time
            //     'booking_fee', //:id,booking_id,tot_amount
            //     // :id,booking_id,amount
            //     'booking_inventory', // :id,booking_id,inventory_id
            //     'booking_staff', // :id,booking_id,user_id
            //     'booking_staff.user', // :id,name,email,contact_number
            //     // Filter customers by ID
            //     'customers' => function ($q) use ($customerId) {
            //         $q->where('customers.id', $customerId);
            //     },
            //     // Filter customer manifests by customer ID
            //     'customer_manifests' => function ($q) use ($customerId) {
            //         $q->where('customer_id', $customerId);
            //     },
            //     // Filter nested relation (booking_questionnaire) from customers
            //     'customers.booking_questionnaire' => function ($q) use ($customerId) {
            //         $q->where('customer_id', $customerId);
            //     },
            // ])
            // ->select([
            //     'id',
            //     'lead_name',
            //     'user_id',
            //     'status_booking_id',
            //     'due_date',
            //     'tot_paid',
            //     'grand_tot_due',
            //     'service_id',
            //     'season_id',
            //     'inventory_id',
            //     'created_at'
            // ])
            //->whereDate('due_date', '2025-01-01')
            // ->get();

            $leadGuides = User::with('roles:id,name')
                ->whereHas('roles', function ($query) {
                    $query->whereIn('id', [5]);
                })
                ->when($bookingItem->booking->team_id, function ($query, $teamId) {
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
            $safetyGuides = User::with('roles:id,name')
                ->whereHas('roles', function ($query) {
                    $query->whereIn('id', [6]);
                })
                ->when($bookingItem->booking->team_id, function ($query, $teamId) {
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

            $typeGroups = TypeGroup::select('id', 'name')->get();
            $ageGroups = collect(Questionnaire::AGES);
            $typeGender = collect(Questionnaire::GENDERS);
            $documents = collect(Questionnaire::DOCUMENTS);
            $typeConfirmation = TypeConfirmation::whereIn('id', [1, 2])->select('id', 'name')->get();
            $typeReferral = TypeReferral::select('id', 'name')->get();
            $team = Team::select('id', 'name', 'description', 'color')->with('file_image', 'file_logo')->find($bookingItem->team_id);
            $settings = LookupItem::settingsForTeam($bookingItem->booking->team_id ?? $bookingItem->team_id);
            $questionnaire = Questionnaire::with('fields')
                ->where('service_id', $bookingItem->service_id)
                ->where('season_id', $bookingItem->season_id)
                ->first();

            $questionnaireFlat = $questionnaire->fields->map(function ($field) {
                if ($field->pivot->visable == 1) {
                    // if ($field->type_input_id == 18) {
                    //     $field->options = TypeConfirmation::all()->pluck('name', 'id')->toArray();
                    // }
                    return [
                        "id"                   => $field->id,
                        "question"             => $field->question,
                        "description"          => $field->description,
                        "slug"                 => $field->slug,
                        "options"              => $field->options,
                        "conditional_logic"    => $field->conditional_logic,
                        "type_input_id"        => $field->type_input_id,
                        "type_data_id"         => $field->type_data_id,
                        "required"             => $field->pivot->required,
                        "visable"              => $field->pivot->visable,
                        "sort_order"           => $field->pivot->sort_order,
                        "questionnaire_id"     => $field->pivot->questionnaire_id,
                        "questionnaire_field_id" => $field->pivot->questionnaire_field_id,
                    ];
                }
            })->filter();
            //dd($questionnaireFlat);

            //$bookingId = request()->route('bookingId');
            //dd($typeReferral);
            return Inertia::render('Questionnaire', [
                'booking' => $bookingItem->booking,
                'bookingItem' => $bookingItem,
                'leadGuides' => $leadGuides,
                'safetyGuides' => $safetyGuides,
                'typeGroups' => $typeGroups,
                'ageGroups' => $ageGroups,
                'typeGender' => $typeGender,
                'documents' => $documents,
                'typeReferral' => $typeReferral,
                'typeConfirmation' => $typeConfirmation,
                'questionnaire' => $questionnaireFlat,
                'indemnityDocument' => IndemnityDocumentService::document(),
                'canSendIndemnityEmail' => app(EmailDispatchService::class)->canSendAutomatic($bookingItem->booking->team_id ?? $bookingItem->team_id, EmailDispatchService::SETTING_AUTO_QUESTIONNAIRE),
                'forceAdultGuardianSelection' => $settings['force_adult_guardian_selection'] ?? false,
                'team' => $team,
            ]);
        } catch (InvalidSignatureException $e) {
            // return Inertia::render('Front/BookingQuestionnaire/Expired', [
            //     'message' => 'Your check-in link has expired. Please restart the process.'
            // ]);
            return redirect()->route('booking-questionnaire.index');
        }
    }



    /**
     * Display the specified resource.
     */
    public function show(BookingQuestionnaire $bookingQuestionnaire)
    {
        $bookingId = request()->route('bookingId');
        return Inertia::render('Questionnaire', ['bookingId' => $bookingId]);
    }

    public function getContinents()
    {
        return Continent::orderBy('name')->where('name', '!=', ' ')->wherenotnull('name')->get();
    }

    public function getCountries($continentId)
    {
        return Country::select('id', 'nationality as name')->where('continent_id', $continentId)->where('name', '!=', ' ')->wherenotnull('name')->orderBy('name')->get();
    }

    public function getStates($countryId)
    {
        return State::where('country_id', $countryId)->where('name', '!=', ' ')->wherenotnull('name')->orderBy('name')->get();
    }

    private function rememberIndemnityView(Request $request, int $bookingItemId, ?int $customerId, string $version): void
    {
        $meta = [
            'viewed_at' => now()->toDateTimeString(),
            'viewed_ip' => $request->ip(),
            'viewed_user_agent' => $request->userAgent(),
            'document_version' => $version,
            'expires' => $request->query('expires') !== null ? $request->integer('expires') : null,
        ];

        $request->session()->put($this->indemnityViewSessionKey($bookingItemId), $meta);

        if ($customerId) {
            $request->session()->put($this->indemnityViewSessionKey($bookingItemId, $customerId), $meta);
        }
    }

    private function indemnityViewMeta(Request $request, int $bookingItemId, ?int $customerId = null): array
    {
        if ($customerId) {
            $specific = $request->session()->get($this->indemnityViewSessionKey($bookingItemId, $customerId));
            if ($specific) {
                return $specific;
            }
        }

        return $request->session()->get($this->indemnityViewSessionKey($bookingItemId), []);
    }

    private function indemnityViewSessionKey(int $bookingItemId, ?int $customerId = null): string
    {
        return 'indemnity_viewed.' . $bookingItemId . '.' . ($customerId ?: 'booking');
    }

    private function createPhotoVideoDeclinedAlert(Booking $booking, BookingItem $bookingItem, Customer $customer, CustomerManifest $manifest): void
    {
        $teamId = $booking->team_id ?? $bookingItem->team_id;
        $typeId = TypeAlert::where('slug', TypeAlert::PHOTO_VIDEO_DECLINED)->value('id');
        if (!$typeId) {
            Log::warning('Photo/video refusal alert type is not configured.', ['booking_item_id' => $bookingItem->id]);

            return;
        }

        $alert = Alert::create([
            'alert_text' => $this->checkInAlertText('Photo/video consent declined', $customer, $booking),
            'alert_link' => route('admin.bookings.add', ['booking' => $booking->id, 'booking_item_id' => $bookingItem->id], false),
            'type_alert_id' => $typeId,
            'team_id' => $teamId,
            'booking_id' => $booking->id,
            'booking_item_id' => $bookingItem->id,
            'customer_id' => $customer->id,
            'customer_manifest_id' => $manifest->id,
        ]);

        $users = User::where('team_id', $teamId)
            ->whereHas('roles', fn ($query) => $query->whereIn('name', ['Manager', 'Consultant']))
            ->pluck('id');
        $alert->users()->attach($users);
    }

    private function checkInAlertText(string $reason, ?Customer $customer, ?Booking $booking): string
    {
        $name = trim((string) ($customer?->full_name ?: $customer?->email_address ?: 'Unknown guest'));
        $reference = trim((string) ($booking?->reference ?: 'Unknown booking'));

        return "{$reason}: {$name} / {$reference}";
    }
}
