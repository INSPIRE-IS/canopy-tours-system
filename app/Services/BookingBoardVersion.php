<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use WeakMap;

final class BookingBoardVersion
{
    private static ?WeakMap $written = null;

    public static function current(int $teamId): string
    {
        return DB::table('booking_board_versions')->useWritePdo()->where('team_id', $teamId)->value('version') ?? '0';
    }

    public static function changed(int $teamId): void
    {
        if ($teamId <= 0) {
            return;
        }

        // Write within the business transaction: commit and rollback cover both rows.
        // Key by the actual transaction, not the request (which can commit more than once).
        $transaction = null;
        if (DB::transactionLevel() > 0) {
            $connection = DB::connection()->getName();
            $transaction = app('db.transactions')->getPendingTransactions()->last(
                fn ($record) => $record->connection === $connection
            );
            if ($transaction && isset(self::$written[$transaction][$teamId])) {
                return;
            }
        }

        DB::table('booking_board_versions')->upsert(
            [['team_id' => $teamId, 'version' => (string) Str::uuid()]],
            ['team_id'],
            ['version']
        );

        if ($transaction) {
            self::$written ??= new WeakMap;
            self::$written[$transaction] ??= [];
            self::$written[$transaction][$teamId] = true;
        }
    }
}
