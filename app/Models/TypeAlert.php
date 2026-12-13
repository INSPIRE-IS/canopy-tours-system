<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TypeAlert extends Model
{
    use HasFactory;

    public const PHOTO_VIDEO_DECLINED = 'photo_video_declined';

    protected $table = 'type_alerts';

    protected $fillable = [
        'name',
        'slug',
    ];

    public function alerts()
    {
        return $this->belongsToMany(Alert::class, 'alerts', 'type_alert_id', 'alert_id');
    }
}
