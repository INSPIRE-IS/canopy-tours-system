<?php

use App\Models\CustomerIndemnityDocument;
use App\Models\TypeAlert;
use App\Models\User;
use App\Services\IndemnityDocumentService;
use App\Services\KarkloofIndemnity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia;

function karkloofIndemnityFixture(bool $minor, string $siteName = 'Karkloof Canopy Tour'): array
{
    Storage::fake('public');
    $teamId = DB::table('teams')->insertGetId(['name' => $siteName]);
    $version = IndemnityDocumentService::documentForSite($siteName)['version'];
    $serviceId = DB::table('services')->insertGetId(['name' => 'Test Canopy Tour', 'capacity' => 8, 'team_id' => $teamId]);
    $seasonId = DB::table('seasons')->insertGetId([
        'name' => 'Test Season', 'start_date' => '2032-01-01', 'end_date' => '2032-12-31',
        'rake_rate_adult' => 895, 'rake_rate_child' => 795, 'rake_rate_guide' => 0, 'service_id' => $serviceId, 'team_id' => $teamId,
    ]);
    $inventoryId = DB::table('inventories')->insertGetId(['service_id' => $serviceId, 'season_id' => $seasonId, 'team_id' => $teamId]);
    DB::table('questionnaires')->insert(['service_id' => $serviceId, 'season_id' => $seasonId, 'team_id' => $teamId]);
    foreach (['is_agree' => 'Agree', 'signature' => 'Signature'] as $slug => $label) {
        $questionId = DB::table('questions')->insertGetId(['slug' => $slug, 'name' => $label, 'type' => 'indemnity', 'is_visible' => true]);
        DB::table('question_site')->insert([
            'question_id' => $questionId, 'service_id' => $serviceId, 'season_id' => $seasonId, 'enabled' => true, 'sort_order' => 1,
        ]);
    }
    $customerId = DB::table('customers')->insertGetId(['full_name' => 'Test Participant']);
    $bookingId = DB::table('bookings')->insertGetId([
        'lead_name' => 'Test Participant', 'tot_paid' => 0, 'grand_tot_due' => 895,
        'reference' => 'REF-KCTTEST', 'customer_id' => $customerId, 'team_id' => $teamId,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $bookingItemId = DB::table('booking_items')->insertGetId([
        'booking_id' => $bookingId, 'service_id' => $serviceId, 'season_id' => $seasonId, 'inventory_id' => $inventoryId,
        'pax_adults' => $minor ? 0 : 1, 'pax_children' => $minor ? 1 : 0, 'team_id' => $teamId,
    ]);
    DB::table('booking_fees')->insert(['booking_item_id' => $bookingItemId, 'tot_paid' => 0, 'tot_amount' => 895, 'team_id' => $teamId]);
    DB::table('booking_items_customer')->insert(['booking_item_id' => $bookingItemId, 'customer_id' => $customerId, 'team_id' => $teamId]);
    DB::table('customer_manifests')->insert([
        'booking_item_id' => $bookingItemId, 'customer_id' => $customerId, 'team_id' => $teamId,
        'type' => $minor ? 'child' : 'adult', 'is_indemnity' => false,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $manifest = [
        'booking_item_id' => $bookingItemId, 'customer_id' => $customerId, 'full_name' => 'Test Participant', 'index' => 1,
        'type' => 'adult', 'age_id' => 2, 'email_address' => null, 'is_agree' => true,
        'signature' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jWZkAAAAASUVORK5CYII=',
    ];

    return [
        'team_id' => $teamId,
        'checkin_url' => URL::temporarySignedRoute('front.booking-questionnaire.checkin', now()->addHour(), [
            'booking_item_id' => $bookingItemId, 'reference' => 'REF-KCTTEST',
        ]),
        'session' => ["indemnity_viewed.{$bookingItemId}.booking" => [
            'document_version' => $version, 'expires' => now()->addHour()->timestamp,
        ]],
        'payload' => ['indemnity_version' => $version, 'customer_manifests' => [$manifest]],
    ];
}

it('uses named Karkloof wording only at Karkloof and revised generic wording elsewhere', function () {
    expect(IndemnityDocumentService::documentForSite('Karkloof Canopy Tour')['version'])->toBe(KarkloofIndemnity::VERSION)
        ->and(IndemnityDocumentService::text(KarkloofIndemnity::document()))->toContain('Mpathana Farm Property CC')
        ->not->toContain('gross negligence', 'Harness no.', 'Witness 1');

    expect(IndemnityDocumentService::text(IndemnityDocumentService::documentForSite('Other Site')))
        ->toContain('site operator', 'Optional photo and video consent')
        ->not->toContain('Mpathana Farm Property CC', 'Karkloof Canopy', 'I allow Canopy Tours to use any pictures');
});

it('does not accept a new declaration without the signed check-in session and rejects a missing authority for a booked child', function () {
    ['session' => $session, 'payload' => $payload] = karkloofIndemnityFixture(true);

    $this->postJson(route('booking-questionnaire.store'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('indemnity_version');

    $this->withSession($session)->postJson(route('booking-questionnaire.store'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('signer_authority');

    $payload['customer_manifests'][0] += ['guardian_name' => 'Visiting Adult', 'signer_authority' => 'guardian_permission'];
    $this->withSession($session)->postJson(route('booking-questionnaire.store'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors(['guardian_contact_name', 'guardian_contact_phone']);

    $this->assertDatabaseCount('customer_indemnity_documents', 0);
    $this->assertDatabaseCount('alerts', 0);
    $this->assertDatabaseHas('customer_manifests', ['is_indemnity' => false]);
});

it('requires a valid photo and video answer and does not accept the old wording version', function () {
    ['session' => $session, 'payload' => $payload] = karkloofIndemnityFixture(false);

    $this->withSession($session)->postJson(route('booking-questionnaire.store'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('photo_video_consent');

    $payload['customer_manifests'][0]['photo_video_consent'] = 'maybe';
    $this->postJson(route('booking-questionnaire.store'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('photo_video_consent');

    $payload['customer_manifests'][0]['photo_video_consent'] = 'no';
    $payload['indemnity_version'] = 'karkloof-v1';
    $this->postJson(route('booking-questionnaire.store'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('indemnity_version');

    $this->assertDatabaseCount('customer_indemnity_documents', 0);
    $this->assertDatabaseHas('customer_manifests', ['is_indemnity' => false]);
});

it('stores the actual signer and participant, the reviewed wording, and the declaration with the signed PDF', function (bool $minor, array $declarations) {
    ['checkin_url' => $url, 'payload' => $payload] = karkloofIndemnityFixture($minor);
    $payload['customer_manifests'][0] += $declarations;
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Questionnaire')->where('indemnityDocument.version', KarkloofIndemnity::VERSION)
        ->has('bookings.customers', 1));
    $this->post(route('booking-questionnaire.store'), $payload)->assertSessionHasNoErrors();

    $document = CustomerIndemnityDocument::sole();
    expect($document->document_version)->toBe(KarkloofIndemnity::VERSION)
        ->and($document->signer_name)->toBe($minor ? 'Visiting Adult' : 'Test Participant')
        ->and($document->document_snapshot['participant_name'])->toBe('Test Participant')
        ->and($document->indemnity_text)->toBe(IndemnityDocumentService::text(KarkloofIndemnity::document()))
        ->and($document->document_snapshot['declarations']['signer_authority'])->toBe($declarations['signer_authority'] ?? null)
        ->and($document->document_snapshot['declarations']['guardian_contact_phone'])->toBe($declarations['guardian_contact_phone'] ?? null)
        ->and($document->document_snapshot['declarations']['photo_video_consent'])->toBe($declarations['photo_video_consent'] ?? null)
        ->and($document->document_snapshot['declarations']['school_consent_reference'])->toBe($declarations['school_consent_reference'] ?? null);

    $pdf = Storage::disk('public')->get($document->signed_pdf_path);
    expect($pdf)->toStartWith('%PDF-');
    expect(hash('sha256', $pdf))->toBe($document->signed_pdf_hash);

    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page
        ->has('bookings.customers', 1)
        ->where('bookings.customers.0.customer.type', $minor ? 'child' : 'adult'));
    $this->assertDatabaseCount('customer_indemnity_documents', 1);
    $this->assertDatabaseCount('alerts', $declarations['photo_video_consent'] === 'no' ? 1 : 0);
})->with([
    'adult, declined photo consent' => [false, ['photo_video_consent' => 'no']],
    'legal guardian, declined photo consent' => [true, [
        'guardian_name' => 'Visiting Adult', 'signer_authority' => 'legal_guardian', 'photo_video_consent' => 'no',
    ]],
    'school reference, express permission' => [true, [
        'guardian_name' => 'Visiting Adult', 'signer_authority' => 'guardian_permission',
        'school_consent_reference' => 'SCHOOL-123', 'photo_video_consent' => 'yes',
    ]],
    'guardian contact, express permission' => [true, [
        'guardian_name' => 'Visiting Adult', 'signer_authority' => 'guardian_permission',
        'guardian_contact_name' => 'Legal Guardian', 'guardian_contact_phone' => '+27820000000',
        'photo_video_consent' => 'no',
    ]],
]);

it('shows one refusal notification on the dashboard and in the bell for site managers and consultants', function () {
    ['team_id' => $teamId, 'checkin_url' => $url, 'payload' => $payload] = karkloofIndemnityFixture(false);
    $otherTeamId = DB::table('teams')->insertGetId(['name' => 'Other Site']);
    $managerRole = DB::table('roles')->insertGetId(['name' => 'Manager']);
    $consultantRole = DB::table('roles')->insertGetId(['name' => 'Consultant']);
    $createUser = function (string $name, int $siteId, ?int $roleId = null): int {
        $userId = DB::table('users')->insertGetId([
            'name' => $name, 'surname' => 'Test', 'email' => $name . '@example.test', 'email_verified_at' => now(),
            'password' => 'not-used-for-login', 'team_id' => $siteId,
        ]);
        if ($roleId) {
            DB::table('role_user')->insert(['user_id' => $userId, 'role_id' => $roleId]);
        }

        return $userId;
    };
    $managerId = $createUser('Manager', $teamId, $managerRole);
    $consultantId = $createUser('Consultant', $teamId, $consultantRole);
    $createUser('OtherManager', $otherTeamId, $managerRole);
    $createUser('OtherRole', $teamId);

    $payload['customer_manifests'][0]['photo_video_consent'] = 'no';
    $this->get($url)->assertOk();
    $this->post(route('booking-questionnaire.store'), $payload)->assertSessionHasNoErrors();

    $typeId = TypeAlert::where('slug', TypeAlert::PHOTO_VIDEO_DECLINED)->sole()->id;
    $alert = DB::table('alerts')->where('type_alert_id', $typeId)->sole();
    $text = 'Photo/video consent declined: Test Participant / REF-KCTTEST';
    expect($alert->alert_text)->toBe($text)
        ->and((int) $alert->team_id)->toBe($teamId)
        ->and((int) $alert->booking_item_id)->toBe($payload['customer_manifests'][0]['booking_item_id'])
        ->and(DB::table('alert_user')->where('alert_id', $alert->id)->orderBy('user_id')->pluck('user_id')->all())
        ->toBe([$managerId, $consultantId]);

    $this->actingAs(User::findOrFail($managerId))->get(route('admin.dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Dashboard')
            ->where('notifications.chart_title', 'Notifications')
            ->where('notifications.data.0.alert_text', $text)
            ->where('notifications.data.0.has_context', true)
            ->where('auth.alertCount', 1)
            ->where('auth.user.alerts.0.alert_text', $text));
});

it('uses the revised signing flow at another site without an environment setting', function () {
    ['checkin_url' => $url, 'payload' => $payload] = karkloofIndemnityFixture(false, 'Other Site');

    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Questionnaire')->where('indemnityDocument.version', 'canopy-v2'));
    $this->postJson(route('booking-questionnaire.store'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('photo_video_consent');

    $payload['customer_manifests'][0]['photo_video_consent'] = 'yes';
    $this->post(route('booking-questionnaire.store'), $payload)->assertSessionHasNoErrors();

    $document = CustomerIndemnityDocument::sole();
    expect($document->document_version)->toBe('canopy-v2')
        ->and($document->indemnity_text)->not->toContain('Karkloof Canopy');
    $this->assertDatabaseCount('alerts', 0);
});

it('lets a signed guest correct their consent with a fresh signature and shows only the newest PDF on the manifest', function () {
    ['team_id' => $teamId, 'checkin_url' => $url, 'payload' => $payload] = karkloofIndemnityFixture(false);
    $payload['customer_manifests'][0]['photo_video_consent'] = 'no';
    $this->get($url)->assertOk();
    $this->post(route('booking-questionnaire.store'), $payload)->assertSessionHasNoErrors();
    $first = CustomerIndemnityDocument::sole();
    $originalPdf = Storage::disk('public')->get($first->signed_pdf_path);

    $this->travel(1)->seconds();
    $this->get($url)->assertOk();
    $corrected = $payload;
    $corrected['customer_manifests'][0]['photo_video_consent'] = 'yes';
    unset($corrected['customer_manifests'][0]['signature']);
    $this->postJson(route('booking-questionnaire.store'), $corrected)
        ->assertUnprocessable()->assertJsonValidationErrors('signature');

    $payload['customer_manifests'][0]['photo_video_consent'] = 'yes';
    $this->post(route('booking-questionnaire.store'), $payload)->assertSessionHasNoErrors();
    $latest = CustomerIndemnityDocument::where('id', '!=', $first->id)->sole();
    expect($latest->signed_at->gt($first->signed_at))->toBeTrue()
        ->and($latest->customer_manifest_id)->toBe($first->customer_manifest_id)
        ->and($latest->document_snapshot['declarations']['photo_video_consent'])->toBe('yes')
        ->and($latest->signature_path)->not->toBe($first->signature_path)
        ->and($first->fresh()->document_snapshot['declarations']['photo_video_consent'])->toBe('no')
        ->and(Storage::disk('public')->get($first->signed_pdf_path))->toBe($originalPdf);
    $this->assertDatabaseCount('customer_manifests', 1);
    $this->assertDatabaseCount('alerts', 1);

    $staffId = DB::table('users')->insertGetId([
        'name' => 'Staff', 'surname' => 'Tester', 'email' => 'staff@example.test',
        'email_verified_at' => now(), 'password' => 'not-used-for-login', 'team_id' => $teamId,
    ]);
    $this->actingAs(User::findOrFail($staffId))->get(route('admin.bookings.add', [
        'booking' => $latest->booking_id, 'booking_item_id' => $latest->booking_item_id,
    ]))->assertInertia(fn (AssertableInertia $page) => $page->component('Admin/Bookings/Add')
        ->has('manifest', 1)
        ->where('manifest.0.signed_indemnity_document.id', $latest->id));
});
