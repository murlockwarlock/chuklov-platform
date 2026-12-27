<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feedback_configurations', function (Blueprint $table): void {
            $table->string('positive_review_text_ru', 500)->nullable()->after('review_url_en');
            $table->string('positive_review_text_en', 500)->nullable()->after('positive_review_text_ru');
        });
    }

    public function down(): void
    {
        Schema::table('feedback_configurations', function (Blueprint $table): void {
            $table->dropColumn(['positive_review_text_ru', 'positive_review_text_en']);
        });
    }
};
