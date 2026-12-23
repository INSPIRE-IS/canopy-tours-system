<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payfast_verification_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('gateway_id')->nullable();
            $table->string('checkout_reference');
            $table->string('payfast_payment_id');
            $table->boolean('sandbox');
            $table->unsignedSmallInteger('attempt');
            $table->unsignedSmallInteger('max_attempts');
            $table->string('outcome', 32);
            $table->string('reason', 48);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at');

            $table->index(['team_id', 'booking_id']);
            $table->index(['team_id', 'checkout_reference']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payfast_verification_attempts');
    }
};
