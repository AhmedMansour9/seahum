<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const EXPENSE_TABLES = ['expenses', 'recurring_expenses'];

    /**
     * The cash box, and who an expense was for and where its money came from.
     */
    public function up(): void
    {
        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('place', 20);
            $table->decimal('amount', 12, 2);
            $table->date('moved_on')->index();
            $table->string('note')->nullable();
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->date('collected_for')->nullable();
            $table->uuid('transfer_key')->nullable()->index();
            $table->decimal('counted_amount', 12, 2)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['collected_for', 'delivery_man_id']);
        });
        foreach (self::EXPENSE_TABLES as $expenseTable) {
            Schema::table($expenseTable, function (Blueprint $table) {
                $table->unsignedBigInteger('staff_id')->nullable()->index();
                $table->string('paid_from', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::EXPENSE_TABLES as $expenseTable) {
            Schema::table($expenseTable, function (Blueprint $table) {
                $table->dropIndex(['staff_id']);
                $table->dropColumn(['staff_id', 'paid_from']);
            });
        }
        Schema::dropIfExists('cash_movements');
    }
};
