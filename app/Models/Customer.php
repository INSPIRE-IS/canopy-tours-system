<?php

namespace App\Models;

use App\Traits\RefreshesBookingBoard;
use App\Services\BookingBoardVersion;
use App\Traits\Auditable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use SoftDeletes, Auditable, HasFactory, RefreshesBookingBoard;

    public $table = 'customers';

    protected $dates = [
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    protected $fillable = [
        'full_name',
        'email_address',
        'contact_number',
        'nationality_id',
        'age',
        'parent_id',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    protected function serializeDate(DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    public function parent()
    {
        return $this->belongsTo(Customer::class, 'parent_id');
    }

    public function nationality()
    {
        return $this->belongsTo(Country::class, 'nationality_id');
    }

    public function booking()
    {
        return $this->belongsToMany(Booking::class);
    }

    public function manifest()
    {
        return $this->hasMany(CustomerManifest::class);
    }

    public function booking_questionnaire()
    {
        return $this->hasOne(BookingQuestionnaire::class);
    }

    public function bookingItems()
    {
        return $this->belongsToMany(BookingItem::class, 'booking_items_customer')
            ->withPivot(['team_id', 'is_lead'])
            ->withTimestamps();
    }

    public function booking_discount_items()
    {
        return $this->belongsToMany(BookingDiscountItem::class, 'customer_discounts');
    }

    protected function refreshBookingBoard(): void
    {
        // A customer may appear on tours at more than one site.
        if (empty($this->getRawOriginal('id'))) {
            return;
        }

        $teams = $this->bookingItems()->withoutGlobalScopes()->whereNull('booking_items.deleted_at')
            ->distinct()->pluck('booking_items.team_id');
        foreach ($teams as $teamId) {
            if ($teamId) {
                BookingBoardVersion::changed((int) $teamId);
            }
        }
    }

}
