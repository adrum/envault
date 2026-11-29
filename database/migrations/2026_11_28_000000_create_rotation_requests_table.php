<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('rotation_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('variable_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('app_id')->constrained()->cascadeOnDelete();
            $table->uuid('batch_id')->nullable();
            $table->text('reason');
            $table->string('source', 16);
            $table->char('flagged_fingerprint', 64)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution', 16)->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();

            $table->index(['variable_id', 'resolved_at']);
            $table->index(['app_id', 'resolved_at']);
            $table->index(['environment_id', 'resolved_at']);
            $table->index('batch_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rotation_requests');
    }
};
