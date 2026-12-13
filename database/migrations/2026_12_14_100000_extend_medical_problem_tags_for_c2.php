<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('medical_problem_tags', function (Blueprint $table): void {
            $table->boolean('is_global')->default(false)->after('group_name');
            $table->string('direction_key', 64)->nullable()->after('is_global');
            $table->index(
                ['organization_id', 'is_global', 'is_active', 'sort_order'],
                'medical_problem_tags_global_active_order_index',
            );
        });

        Schema::table('medical_session_root_causes', function (Blueprint $table): void {
            $table->foreignId('medical_problem_tag_id')->nullable()->after('medical_cause_definition_id');
            $table->foreign(['organization_id', 'medical_problem_tag_id'])
                ->references(['organization_id', 'id'])
                ->on('medical_problem_tags')
                ->restrictOnDelete();
            $table->index(
                ['organization_id', 'medical_session_id', 'medical_problem_tag_id'],
                'medical_session_root_causes_tag_index',
            );
        });
    }

    public function down(): void
    {
        throw new LogicException('Medical C-2 history is preserved by forward-only migrations.');
    }
};
