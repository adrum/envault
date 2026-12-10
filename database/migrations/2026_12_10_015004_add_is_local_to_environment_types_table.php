<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Marks environment types used for local development. `envault push`
     * only sends a .env up to environments of these types.
     */
    public function up(): void
    {
        Schema::table('environment_types', function (Blueprint $table) {
            $table->boolean('is_local')->default(false)->after('per_app_limit');
        });

        DB::table('environment_types')
            ->whereIn(DB::raw('lower(name)'), ['local', 'development', 'dev'])
            ->update(['is_local' => true]);
    }

    public function down(): void
    {
        Schema::table('environment_types', function (Blueprint $table) {
            $table->dropColumn('is_local');
        });
    }
};
