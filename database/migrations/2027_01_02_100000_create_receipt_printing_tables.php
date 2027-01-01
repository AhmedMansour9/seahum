<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The computers receipts print on, and the receipts sent to them from the delivery app.
     */
    public function up(): void
    {
        Schema::create('print_stations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('token_hash', 64)->unique();
            $table->string('signal_key', 40);
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
        });
        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedBigInteger('print_station_id')->nullable();
            $table->unsignedBigInteger('requested_by');
            $table->string('failure_reason', 50)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_jobs');
        Schema::dropIfExists('print_stations');
    }
};
