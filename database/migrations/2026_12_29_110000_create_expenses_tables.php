<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Money spent on running the shop, and the monthly expenses that record themselves on their day.
     */
    public function up(): void
    {
        Schema::create('recurring_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('category', 30);
            $table->decimal('amount', 12, 2);
            $table->string('note')->nullable();
            $table->unsignedTinyInteger('day_of_month');
            $table->date('next_due_on')->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->string('category', 30);
            $table->decimal('amount', 12, 2);
            $table->date('spent_on')->index();
            $table->string('note')->nullable();
            $table->unsignedBigInteger('recurring_expense_id')->nullable()->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('recurring_expenses');
    }
};
