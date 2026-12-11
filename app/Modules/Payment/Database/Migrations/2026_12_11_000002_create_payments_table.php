<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_setting_id')->nullable()->constrained('payment_settings')->nullOnDelete();
            // Money is always stored as an exact decimal, never a float.
            $table->decimal('amount', 12, 2);
            $table->decimal('expected_amount', 12, 2)->nullable();
            $table->date('paid_at');
            $table->string('method', 20)->default('cash');
            $table->text('note')->nullable();
            $table->string('status', 20)->default('confirmed')->index();
            // Supplied by the admin UI, prevents an accidental double submit.
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->foreignId('confirmed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
