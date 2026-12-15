<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quiz_questions', function (Blueprint $table) {
            $table->unsignedSmallInteger('order')->default(0)->after('question_id');
        });

        // Backfill existing rows preserving their original insertion order per quiz.
        DB::statement(<<<'SQL'
            UPDATE quiz_questions
            SET "order" = (
                SELECT COUNT(*)
                FROM quiz_questions AS earlier
                WHERE earlier.quiz_id = quiz_questions.quiz_id
                  AND earlier.id <= quiz_questions.id
            )
        SQL);
    }

    public function down(): void
    {
        Schema::table('quiz_questions', function (Blueprint $table) {
            $table->dropColumn('order');
        });
    }
};
