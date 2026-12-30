<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_board_versions', function (Blueprint $table) {
            $table->foreignId('team_id')->primary()->constrained('teams')->cascadeOnDelete();
            $table->uuid('version');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_board_versions');
    }
};
