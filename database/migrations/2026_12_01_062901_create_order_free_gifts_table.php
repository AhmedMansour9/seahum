<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_free_gifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->string('source', 40);
            $table->string('name');
            $table->timestamps();

            $table->unique(['order_id', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_free_gifts');
    }
};
