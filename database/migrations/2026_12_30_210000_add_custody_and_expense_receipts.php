<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Money the admins hold to spend from, and receipts photographed before their expense is written.
     */
    public function up(): void
    {
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('custody_of')->nullable()->index();
        });
        Schema::create('expense_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('image');
            $table->string('storage', 20)->default('public');
            $table->unsignedBigInteger('expense_id')->nullable()->index();
            $table->unsignedBigInteger('created_by')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_receipts');
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->dropIndex(['custody_of']);
            $table->dropColumn('custody_of');
        });
    }
};
