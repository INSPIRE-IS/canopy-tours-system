<?php

namespace App\Models;

use App\Traits\Auditable;
use App\Traits\RefreshesBookingBoard;
use App\Traits\MultiTenantModelTrait;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Season extends Model
{
    use Auditable, HasFactory, MultiTenantModelTrait, SoftDeletes, RefreshesBookingBoard;

    public $table = 'seasons';

    protected $dates = [
        'start_date',
        'end_date',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    protected $fillable = [
        'service_id',
        'name',
        'start_date',
        'end_date',
        'rake_rate_adult',
        'rake_rate_child',
        'rake_rate_guide',
        'allow_internal_price_override',
        'internal_only',
        'include_public_extras',
        'status',
        'created_by_id',
        'updated_by_id',
        'created_at',
        'updated_at',
        'deleted_at',
        'team_id',
    ];

    protected $casts = [
        'allow_internal_price_override' => 'boolean',
        'internal_only' => 'boolean',
        'include_public_extras' => 'boolean',
        'status' => 'boolean',
    ];

    protected function serializeDate(DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    public function created_by()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function updated_by()
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }

    public function service()
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }

    public function inventory()
    {
        return $this->hasOne(Inventory::class); // ✅ correct
    }

    public function extras()
    {
        return $this->hasMany(SeasonExtra::class)->orderBy('sort_order')->orderBy('id');
    }
}
