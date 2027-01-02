<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('medical_session_root_causes', function (Blueprint $table): void {
            $table->unsignedTinyInteger('tier')->nullable()->after('is_primary');
            $table->index(
                ['organization_id', 'medical_session_id', 'tier', 'sort_order'],
                'medical_session_root_causes_tier_index',
            );
        });
    }

    public function down(): void
    {
        throw new LogicException('Medical session root-cause tiers are preserved by forward-only migrations.');
    }
};
