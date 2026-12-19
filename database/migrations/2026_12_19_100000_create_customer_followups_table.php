<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per answer a sales agent gives on a customer in the app's
 * "Aaj ka Kaam" (today's tasks) list - a promise/postponement with its date
 * (and optional time/amount), or why nothing happened (shop closed,
 * refused). Never edited after the fact: a new answer is a new row, so the
 * table is also the history admin reviews (how often a customer was put
 * off, which promises were broken). See App\Services\AgentTaskService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_followups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('kind', 20);            // recovery | order
            $table->string('outcome', 20);         // promised | shop_closed | refused | other
            $table->dateTime('follow_up_at')->nullable(); // promised: when to come back
            $table->boolean('has_time')->default(false);  // follow_up_at carries a real time, not just a day
            $table->decimal('promised_amount', 15, 2)->nullable();
            $table->string('reason', 50)->nullable();
            $table->text('note')->nullable();
            $table->timestamp('reminded_at')->nullable(); // push reminder for a timed promise sent
            $table->timestamps();

            $table->index(['agent_id', 'customer_id', 'kind']);
            $table->index(['outcome', 'follow_up_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_followups');
    }
};
