<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('variable_versions', function (Blueprint $table) {
            $table->char('fingerprint', 64)->nullable()->after('value')->index();
        });
    }

    public function down(): void
    {
        Schema::table('variable_versions', function (Blueprint $table) {
            $table->dropIndex(['fingerprint']);
            $table->dropColumn('fingerprint');
        });
    }
};
