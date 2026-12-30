<?php

namespace App\Models;

use Carbon\Carbon;
use DateTimeInterface;
use App\Traits\Auditable;
use App\Traits\RefreshesBookingBoard;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class BookingInventory extends Model
{
    use SoftDeletes, HasFactory, Auditable, RefreshesBookingBoard;

    public $table = 'booking_inventories';

    protected $dates = [
        'date',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    protected $fillable = [

        'booking_item_id',
        'booking_detail_id',
        'date',
        'adults',
        'children',
        'guides',
        'pax',
        'inventory_type_day_id',
        'inventory_time_slot_id',
        'inventory_override_id',
        'team_id',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    protected function serializeDate(DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    public function service()
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    public function season()
    {
        return $this->belongsTo(Season::class, 'season_id');
    }

    public function booking_detail()
    {
        return $this->belongsTo(BookingDetail::class, 'booking_detail_id');
    }

    public function getDateAttribute($value)
    {
        return $value ? Carbon::parse($value)->format(config('panel.date_format')) : null;
    }

    public function setDateAttribute($value)
    {
        $this->attributes['date'] = $value ? Carbon::createFromFormat(config('panel.date_format'), $value)->format('Y-m-d') : null;
    }

    public function inventory_type_day()
    {
        return $this->belongsTo(InventoryTypeDay::class, 'inventory_type_day_id');
    }

    public function inventory_time_slot()
    {
        // BookingInventory records may reference time slots that were later soft-deleted.
        // We still need the start_time for historical bookings (check-in expiry, admin views).
        return $this->belongsTo(InventoryTimeSlot::class, 'inventory_time_slot_id')->withTrashed();
    }

    public function inventory_override()
    {
        return $this->belongsTo(InventoryOverride::class, 'inventory_override_id');
    }

    public function booking_item()
    {
        return $this->belongsTo(BookingItem::class, 'booking_item_id');
    }
}
