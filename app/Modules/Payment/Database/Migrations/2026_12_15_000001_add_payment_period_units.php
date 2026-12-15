<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_settings', function (Blueprint $table) {
            $table->string('period_unit', 10)->default('days')->after('period_days');
            $table->unsignedTinyInteger('period_anchor_day')->nullable()->after('period_unit');
        });
    }

    public function down(): void
    {
        Schema::table('payment_settings', function (Blueprint $table) {
            $table->dropColumn(['period_unit', 'period_anchor_day']);
        });
    }
};
