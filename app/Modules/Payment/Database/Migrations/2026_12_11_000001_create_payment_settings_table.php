<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('period_days')->default(30);
            $table->decimal('amount', 12, 2)->default(0);
            $table->date('first_payment_date')->nullable();
            $table->date('next_payment_date')->nullable();
            $table->date('last_payment_date')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'next_payment_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_settings');
    }
};
