<?php

namespace App\Exports\Reports;

use App\Models\GiftVoucher;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

class OnlineGiftVoucherSalesReportExport extends DefaultValueBinder implements FromCollection, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithHeadings, WithStrictNullComparison
{
    public function __construct(
        private readonly int $teamId,
        private readonly string $startDate,
        private readonly string $endDate,
    ) {
    }

    public function collection(): Collection
    {
        $siteItems = fn ($query) => $query->where('team_id', $this->teamId);

        $vouchers = GiftVoucher::query()
            ->whereNull('gift_vouchers.deleted_at')
            ->where('status_payment_id', 2)
            ->whereBetween('paid_date', [$this->startDate, $this->endDate])
            ->whereHas('gift_voucher_items', $siteItems)
            ->with([
                'gift_voucher_items' => $siteItems,
                'gift_voucher_items.service' => fn ($query) => $query
                    ->withTrashed()
                    ->where(fn ($query) => $query->where('team_id', $this->teamId)->orWhereNull('team_id'))
                    ->select('id', 'name'),
            ])
            ->orderBy('paid_date')
            ->orderBy('id')
            ->get();

        $totalCents = 0;
        $rows = $vouchers->map(function (GiftVoucher $voucher) use (&$totalCents) {
            $items = $voucher->gift_voucher_items;
            $amountCents = (int) round((float) $voucher->grand_tot_due * 100);
            $totalCents += $amountCents;

            return [
                $voucher->paid_date,
                $voucher->voucher_code,
                $voucher->full_name,
                $voucher->email_address,
                $items->pluck('service.name')->filter()->unique()->implode(', '),
                (int) $items->sum('pax_adults'),
                (int) $items->sum('pax_children'),
                $amountCents / 100,
                $voucher->redeemed ? 'Redeemed' : 'Not redeemed',
            ];
        });

        return $rows->push(['Total vouchers', $vouchers->count(), null, null, null, null, null, $totalCents / 100, null]);
    }

    public function headings(): array
    {
        return ['Payment Date', 'Voucher Code', 'Buyer Name', 'Buyer Email', 'Activity', 'Adults', 'Children', 'Amount Paid (ZAR)', 'Redemption Status'];
    }

    public function columnFormats(): array
    {
        return ['H' => '#,##0.00'];
    }

    public function bindValue(Cell $cell, $value): bool
    {
        // Keep buyer-supplied text literal in the spreadsheet and browser preview.
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
