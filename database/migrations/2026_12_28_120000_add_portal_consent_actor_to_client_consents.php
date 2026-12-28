<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_consents', function (Blueprint $table): void {
            $table->unsignedBigInteger('recorded_by_client_id')->nullable()->after('recorded_by_user_id');
            $table->foreign(['organization_id', 'recorded_by_client_id'], 'client_consents_recorded_by_client_fk')
                ->references(['organization_id', 'id'])
                ->on('clients')
                ->nullOnDelete();
            $table->index(['organization_id', 'client_id', 'legal_document_id', 'version', 'recorded_by_client_id'], 'client_consents_portal_replay_index');
        });
    }

    public function down(): void
    {
        throw new LogicException('Consent actor evidence is retained by a forward-only migration.');
    }
};
