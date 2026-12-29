<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The agent's "Aaj ka Kaam" list as it stood each morning. The list itself is
 * worked out live (App\Services\AgentTaskService) and never stored, so without
 * this the admin could not see afterwards who was on it and was never
 * answered. Written once a day by agents:task-reminders at the morning time;
 * the Agent Follow-ups report compares it with that day's answers, payments
 * and sales. Read-only history - nothing else depends on it, and rows older
 * than 180 days are pruned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_task_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('snapshot_date');
            $table->foreignId('agent_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('kind', 20); // recovery | order
            $table->boolean('is_promise')->default(false); // was on the Promises tab
            $table->boolean('is_broken')->default(false);  // ... with its day already passed
            $table->decimal('outstanding', 15, 2)->default(0);
            $table->timestamp('created_at')->nullable();

            $table->unique(['snapshot_date', 'agent_id', 'customer_id', 'kind'], 'agent_task_snapshots_day_unique');
            $table->index(['agent_id', 'snapshot_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_task_snapshots');
    }
};
