<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $type = DB::table('type_alerts')->where('slug', 'photo_video_declined');

        if (!$type->exists()) {
            DB::table('type_alerts')->insert([
                'name' => 'Photo/video consent declined',
                'slug' => 'photo_video_declined',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('type_alerts')
            ->where('slug', 'photo_video_declined')
            ->whereNotIn('id', DB::table('alerts')->select('type_alert_id'))
            ->delete();
    }
};
