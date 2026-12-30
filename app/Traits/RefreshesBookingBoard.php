<?php

namespace App\Traits;

use App\Services\BookingBoardVersion;
use Illuminate\Database\Eloquent\Model;

trait RefreshesBookingBoard
{
    public static function bootRefreshesBookingBoard(): void
    {
        static::saved(function (Model $model) {
            if (array_diff_key($model->getDirty(), ['updated_at' => true])) {
                $model->refreshBookingBoard();
            }
        });

        // Soft-delete restores also fire saved with deleted_at changed.
        static::deleted(fn (Model $model) => $model->refreshBookingBoard());
    }

    protected function refreshBookingBoard(): void
    {
        foreach (array_unique([$this->getRawOriginal('team_id'), $this->getAttribute('team_id')]) as $teamId) {
            if ($teamId) {
                BookingBoardVersion::changed((int) $teamId);
            }
        }
    }
}
