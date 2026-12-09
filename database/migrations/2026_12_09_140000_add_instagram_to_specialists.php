<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('specialists') && ! Schema::hasColumn('specialists', 'instagram')) {
            Schema::table('specialists', function (Blueprint $table): void {
                $table->string('instagram', 255)->nullable()->after('telegram');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('specialists') && Schema::hasColumn('specialists', 'instagram')) {
            Schema::table('specialists', function (Blueprint $table): void {
                $table->dropColumn('instagram');
            });
        }
    }
};
