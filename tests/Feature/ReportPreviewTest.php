<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;

function createReportPreviewUser(): User
{
    $teamId = DB::table('teams')->insertGetId([
        'name' => 'Report Preview Test Site',
        'is_published' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $userId = DB::table('users')->insertGetId([
        'name' => 'Report',
        'surname' => 'Viewer',
        'email' => 'report-viewer@example.test',
        'email_verified_at' => now(),
        'password' => bcrypt('password'),
        'team_id' => $teamId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return User::query()->findOrFail($userId);
}

it('renders every supported report as an online HTML preview', function () {
    $user = createReportPreviewUser();
    $reports = [
        'bookings',
        'payments',
        'checkin_manifest',
        'booking_adjustment',
        'marketing_opt_in',
        'franchise_fees',
        'wholesaler_usage',
        'promo_code_usage',
    ];

    foreach ($reports as $report) {
        $response = $this->actingAs($user)->get(route('admin.reports.preview', [
            'report' => $report,
            'start_date' => '2030-01-01',
            'end_date' => '2030-02-28',
        ]));

        $response
            ->assertOk()
            ->assertHeader('content-type', 'text/html; charset=UTF-8')
            ->assertSee('report-preview-toolbar', false);
    }
});

it('rejects an online preview longer than two months', function () {
    $user = createReportPreviewUser();

    $this->actingAs($user)
        ->getJson(route('admin.reports.preview', [
            'report' => 'bookings',
            'start_date' => '2030-01-15',
            'end_date' => '2030-03-16',
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('end_date');
});

it('requires both dates for an online preview', function () {
    $user = createReportPreviewUser();

    $this->actingAs($user)
        ->getJson(route('admin.reports.preview', [
            'report' => 'bookings',
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['start_date', 'end_date']);
});

it('keeps existing downloads available for ranges longer than two months', function () {
    $user = createReportPreviewUser();

    $this->actingAs($user)
        ->get(route('admin.reports.export', [
            'report' => 'bookings',
            'start_date' => '2030-01-01',
            'end_date' => '2030-12-31',
            'delivery' => 'download',
        ]))
        ->assertOk()
        ->assertHeader('content-disposition');
});

it('reports one row per paid voucher for the users site and includes both payment date boundaries', function () {
    $user = createReportPreviewUser();
    Gate::define('reports_access', fn (User $viewer) => $viewer->is($user));

    $otherTeamId = DB::table('teams')->insertGetId(['name' => 'Other Report Site']);
    $serviceId = DB::table('services')->insertGetId(['name' => 'Canopy Voucher Tour', 'capacity' => 8, 'team_id' => $user->team_id]);
    DB::table('status_payments')->insertOrIgnore([
        ['id' => 1, 'name' => 'Pending'],
        ['id' => 2, 'name' => 'Paid'],
    ]);

    $createVoucher = function (string $code, ?string $paidDate, int $teamId, array $overrides = []) use ($serviceId) {
        $id = DB::table('gift_vouchers')->insertGetId(array_replace([
            'voucher_code' => $code,
            'full_name' => '=1+1',
            'email_address' => 'voucher-buyer@example.test',
            'status_payment_id' => 2,
            'paid_date' => $paidDate,
            'grand_tot_due' => 795.25,
            'created_at' => '2029-12-15 10:00:00',
        ], $overrides));

        DB::table('gift_voucher_items')->insert([
            'gift_voucher_id' => $id,
            'team_id' => $teamId,
            'service_id' => $serviceId,
            'pax_adults' => 0,
            'pax_children' => 1,
        ]);

        return $id;
    };

    $firstId = $createVoucher('VREF-FIRST', '2030-01-01', $user->team_id);
    DB::table('gift_voucher_items')->insert([
        'gift_voucher_id' => $firstId,
        'team_id' => $user->team_id,
        'service_id' => $serviceId,
        'pax_children' => 1,
    ]);
    $createVoucher('VREF-LAST', '2030-01-31', $user->team_id, ['redeemed' => true, 'grand_tot_due' => 895]);
    $createVoucher('VREF-UNPAID', null, $user->team_id, ['status_payment_id' => 1]);
    $createVoucher('VREF-BEFORE', '2029-12-31', $user->team_id);
    $createVoucher('VREF-AFTER', '2030-02-01', $user->team_id);
    $createVoucher('VREF-OTHER', '2030-01-15', $otherTeamId);
    $createVoucher('VREF-DELETED', '2030-01-15', $user->team_id, ['deleted_at' => now()]);

    $params = ['report' => 'online_gift_voucher_sales', 'start_date' => '2030-01-01', 'end_date' => '2030-01-31'];

    $this->actingAs($user)->get(route('admin.reports.preview', $params + ['team_id' => $otherTeamId]))
        ->assertOk()
        ->assertSeeInOrder(['VREF-FIRST', 'VREF-LAST', 'Total vouchers'])
        ->assertSee('Canopy Voucher Tour')
        ->assertSee('voucher-buyer@example.test')
        ->assertSee('Not redeemed')
        ->assertDontSee('VREF-UNPAID')
        ->assertDontSee('VREF-BEFORE')
        ->assertDontSee('VREF-AFTER')
        ->assertDontSee('VREF-OTHER')
        ->assertDontSee('VREF-DELETED');

    $download = $this->get(route('admin.reports.export', $params))->assertOk();
    $this->assertStringContainsString('.xlsx', $download->headers->get('content-disposition'));
    Cell::setValueBinder(new DefaultValueBinder());
    $sheet = IOFactory::load($download->baseResponse->getFile()->getPathname())->getActiveSheet();

    expect($sheet->getCell('A2')->getValue())->toBe('2030-01-01')
        ->and($sheet->getCell('C2')->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($sheet->getCell('C2')->getValue())->toBe('=1+1')
        ->and($sheet->getCell('F2')->getValue())->toBe(0)
        ->and($sheet->getCell('G2')->getValue())->toBe(2)
        ->and($sheet->getCell('I3')->getValue())->toBe('Redeemed')
        ->and($sheet->getCell('B4')->getValue())->toBe(2)
        ->and($sheet->getCell('H4')->getValue())->toBe(1690.25)
        ->and($sheet->getHighestDataRow())->toBe(4);
});

it('requires report access and validates gift voucher dates and delivery on the server', function () {
    $user = createReportPreviewUser();
    $params = ['report' => 'online_gift_voucher_sales'];

    $this->actingAs($user)->getJson(route('admin.reports.preview', $params))->assertForbidden();
    $this->getJson(route('admin.reports.export', $params))->assertForbidden();

    Gate::define('reports_access', fn (User $viewer) => $viewer->is($user));

    $this->getJson(route('admin.reports.export', $params))
        ->assertUnprocessable()->assertJsonValidationErrors(['start_date', 'end_date']);
    $this->getJson(route('admin.reports.export', $params + [
        'start_date' => '2030-01-31', 'end_date' => '2030-01-01', 'delivery' => 'email',
    ]))->assertUnprocessable()->assertJsonValidationErrors(['end_date', 'delivery']);
    $this->getJson(route('admin.reports.preview', $params + [
        'start_date' => '2030-01-01', 'end_date' => '2030-03-02',
    ]))->assertUnprocessable()->assertJsonValidationErrors('end_date');
});
