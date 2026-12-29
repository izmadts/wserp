<?php

namespace App\Console\Commands;

use App\Models\AgentNotification;
use App\Models\AgentTaskSnapshot;
use App\Models\CustomerFollowup;
use App\Models\CustomerPayment;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use App\Services\AgentTaskService;
use App\Services\FcmService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Push reminders for the Sale Agent app's "Aaj ka Kaam" list. Scheduled
 * every five minutes (routes/console.php); each reminder goes out once:
 *
 *  - morning (agent_tasks.morning_time, default 09:00): today's counts;
 *  - evening (agent_tasks.evening_time, default 17:00): what is still
 *    unanswered;
 *  - a promise made with a time: 30 minutes before it (customer_followups.
 *    reminded_at marks it sent).
 *
 *  Also saves each agent's list once a day from the morning time on
 *  (agent_task_snapshots) for the admin Agent Follow-ups report.
 *
 * Morning/evening are sent within two hours of their time only, so a late
 * deploy or a missed cron never sends a "good morning" at midnight. Once per
 * day per agent is enforced through the agent_notifications row FcmService
 * always writes (type task_morning / task_evening).
 */
class SendAgentTaskReminders extends Command
{
    protected $signature = 'agents:task-reminders';

    protected $description = 'Send Sale Agent app task reminders (morning, evening, timed promises)';

    public function handle(AgentTaskService $tasks, FcmService $fcm)
    {
        $now = now();
        $settings = $tasks->settings();
        $sent = 0;

        $agents = User::where('role', 'sales_agent')->where('is_active', true)->get();

        // Save each agent's list once a day, from the morning time on, for
        // the admin Agent Follow-ups report (who was on it and never got an
        // answer). Never allowed to stop the reminders below.
        $lists = [];
        if ($now->gte(Carbon::parse($now->toDateString() . ' ' . $settings['morning_time']))) {
            foreach ($agents as $agent) {
                $key = 'agent_task_snapshot:' . $agent->id . ':' . $now->toDateString();
                if (Cache::has($key)) {
                    continue;
                }
                try {
                    $lists[$agent->id] = $tasks->build($agent, $now);
                    $tasks->snapshot($agent, $lists[$agent->id], $now);
                    Cache::put($key, true, $now->copy()->endOfDay()->addHour());
                } catch (\Throwable $e) {
                    Log::warning('Agent task snapshot failed', ['agent_id' => $agent->id, 'error' => $e->getMessage()]);
                }
            }
            try {
                if (!Cache::has($prunedKey = 'agent_task_snapshot:pruned:' . $now->toDateString())) {
                    AgentTaskSnapshot::where('snapshot_date', '<', $now->copy()->subDays(180)->toDateString())->delete();
                    Cache::put($prunedKey, true, $now->copy()->endOfDay()->addHour());
                }
            } catch (\Throwable $e) {
                Log::warning('Agent task snapshot prune failed', ['error' => $e->getMessage()]);
            }
        }

        foreach (['morning' => $settings['morning_time'], 'evening' => $settings['evening_time']] as $slot => $time) {
            $at = Carbon::parse($now->toDateString() . ' ' . $time);
            if ($now->lt($at) || $now->gt($at->copy()->addHours(2))) {
                continue;
            }
            foreach ($agents as $agent) {
                $type = 'task_' . $slot;
                if (AgentNotification::where('user_id', $agent->id)->where('type', $type)->where('created_at', '>=', $now->copy()->startOfDay())->exists()) {
                    continue;
                }
                $s = ($lists[$agent->id] ?? $tasks->build($agent, $now))['summary'];
                if ($s['pending_total'] === 0) {
                    continue;
                }
                [$title, $body] = $slot === 'morning'
                    ? ['آج کا کام', "آج {$s['recovery']} ریکوری، {$s['order']} آرڈر فالو اپ اور {$s['promises']} وعدے ہیں۔"
                        . ($s['broken'] > 0 ? " {$s['broken']} وعدے ٹوٹ چکے ہیں۔" : '')]
                    : ['کام باقی ہے', "{$s['pending_total']} کسٹمرز کا ابھی تک کوئی جواب نہیں دیا گیا۔"];
                $fcm->sendToUser($agent, $title, $body, ['type' => $type]);
                $sent++;
            }
        }

        // Timed promises: remind 30 minutes before (or right away if the
        // promise was made for less than 30 minutes from now).
        $due = CustomerFollowup::with('customer', 'agent')
            ->where('outcome', 'promised')->where('has_time', true)->whereNull('reminded_at')
            ->whereBetween('follow_up_at', [$now->copy()->subMinutes(10), $now->copy()->addMinutes(30)])
            ->get();

        foreach ($due as $promise) {
            // Only the agent's latest answer counts - a newer answer replaces it.
            $newer = CustomerFollowup::where('agent_id', $promise->agent_id)->where('customer_id', $promise->customer_id)
                ->where('kind', $promise->kind)->where('id', '>', $promise->id)->exists();
            // Already kept: a payment (recovery) / sale (order) recorded since it was made.
            $kept = $promise->kind === 'recovery'
                ? SalePayment::where('customer_id', $promise->customer_id)->where('status', '!=', 'rejected')->where('created_at', '>=', $promise->created_at)->exists()
                    || CustomerPayment::where('customer_id', $promise->customer_id)->where('created_at', '>=', $promise->created_at)->exists()
                : Sale::where('customer_id', $promise->customer_id)->where('status', '!=', 'cancelled')->where('created_at', '>=', $promise->created_at)->exists();
            $promise->forceFill(['reminded_at' => $now])->saveQuietly();
            if ($newer || $kept || !$promise->agent || !$promise->agent->is_active || !$promise->customer) {
                continue;
            }
            $what = $promise->kind === 'recovery'
                ? 'ریکوری' . ($promise->promised_amount ? ' Rs ' . number_format((float) $promise->promised_amount) : '')
                : 'آرڈر';
            $fcm->sendToUser($promise->agent, 'وعدے کا وقت', "{$promise->customer->name}: {$promise->follow_up_at->format('g:i A')} بجے {$what} کا وعدہ", [
                'type' => 'task_promise',
                'customer_id' => $promise->customer_id,
            ]);
            $sent++;
        }

        $this->info("Reminders sent: {$sent}");
        return self::SUCCESS;
    }
}
