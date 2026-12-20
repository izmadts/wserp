<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A sales agent asking for one of their customers to be stopped (marked
 * inactive), with the reason. Nothing changes until an admin approves it in
 * Pending Approvals: approving sets customers.is_active = false, rejecting
 * leaves the customer as it was. Agents can no longer flip is_active
 * themselves (Api\Agent\CustomerController / Agent\CustomerController).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_stop_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 50);
            $table->text('note');
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['agent_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_stop_requests');
    }
};
