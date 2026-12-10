<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Proposals: changes to an environment's variables, from the CLI or an
     * MCP client, waiting for someone to approve them in the web app. Each
     * item is one change; the proposal records who proposed it, who reviewed
     * it and what was applied, so it doubles as the history.
     */
    public function up(): void
    {
        Schema::create('proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('app_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('proposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 16);
            $table->string('client_name')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'app_id', 'environment_id']);
        });

        Schema::create('proposal_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
            $table->string('action', 16);
            $table->string('key');
            $table->text('value')->nullable();
            $table->char('base_fingerprint', 64)->nullable();
            $table->boolean('existed')->default(false);
            $table->string('status', 16)->default('pending');
            $table->timestamps();

            $table->index(['proposal_id', 'key']);
        });

        Schema::table('environment_types', function (Blueprint $table) {
            $table->boolean('requires_approval')->default(false)->after('is_local');
        });
    }

    public function down(): void
    {
        Schema::table('environment_types', function (Blueprint $table) {
            $table->dropColumn('requires_approval');
        });

        Schema::dropIfExists('proposal_items');
        Schema::dropIfExists('proposals');
    }
};
