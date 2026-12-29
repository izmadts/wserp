<?php

namespace App\Services;

use App\Models\AgentTaskSnapshot;
use App\Models\Customer;
use App\Models\CustomerFollowup;
use App\Models\CustomerPayment;
use App\Models\CustomerStopRequest;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds a sales agent's "Aaj ka Kaam" (today's tasks) list for the Sale
 * Agent app, worked out live from the ledger every time - nothing is
 * generated or stored per day, so it can never go stale.
 *
 * Covers the agent's own customers (customers.created_by_agent_id, the same
 * set the agent API lets them see) and puts each one in at most one place
 * per kind:
 *
 *  - recovery: still owes money (balance minus payments waiting for admin
 *    approval) and the oldest unpaid invoice is older than the customer's
 *    credit days (or the agent_tasks.recovery_after_days Setting).
 *  - order: active customer who hasn't ordered for longer than usual. "Usual"
 *    is per customer: 1.5x their average gap between orders (needs 3+ order
 *    days, clamped to 3-30 days); otherwise the agent_tasks.order_gap_days
 *    Setting (default 7).
 *  - promises: the agent's latest answer was "promised" (wada / come back
 *    later) and that date has arrived. A promise is kept as soon as a
 *    payment (recovery) or a sale (order) is recorded after it was made; a
 *    promise whose day has passed unkept is "broken" and stays until the
 *    agent answers again.
 *
 * A customer the agent has asked to stop (CustomerStopRequest, pending admin
 * approval) leaves the order list at once; once approved the customer is
 * inactive and stays off it. Money still owed keeps it on the recovery list
 * either way - stopping a customer never stops the collection.
 *
 * A customer drops off today's list once something happened today: a
 * payment/sale was recorded (done) or the agent answered "shop closed" /
 * "refused" / "other" (answered). A promise for a later day hides it until
 * that day.
 */
class AgentTaskService
{
    /** customer_id => true for customers with a pending stop request (set per build()). */
    private Collection $stopPending;

    public function __construct()
    {
        $this->stopPending = collect();
    }

    public function settings(): array
    {
        $int = fn (string $key, int $default) => max(1, (int) (Setting::get($key) ?: $default));

        return [
            'order_gap_days' => $int('agent_tasks.order_gap_days', 7),
            'recovery_after_days' => $int('agent_tasks.recovery_after_days', 3),
            'max_postpone_days' => $int('agent_tasks.max_postpone_days', 7),
            'morning_time' => Setting::get('agent_tasks.morning_time') ?: '09:00',
            'evening_time' => Setting::get('agent_tasks.evening_time') ?: '17:00',
        ];
    }

    public function build(User $agent, ?Carbon $now = null): array
    {
        $now = $now ? $now->copy() : now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();
        $settings = $this->settings();

        $customers = Customer::where('created_by_agent_id', $agent->id)
            ->get(['id', 'code', 'name', 'phone', 'mobile', 'address', 'city', 'is_active', 'credit_days', 'created_at'])
            ->keyBy('id');

        $this->stopPending = collect();
        $empty = ['summary' => $this->summary([], [], [], 0, 0) + ['stop_pending' => 0], 'recovery' => [], 'order' => [], 'promises' => [], 'stop_requests' => [], 'settings' => $settings];
        if ($customers->isEmpty()) {
            return $empty;
        }
        $ids = $customers->keys()->all();

        // ---- Money owed -------------------------------------------------
        $stats = Customer::ledgerStats();
        $pending = SalePayment::where('status', 'pending')->whereIn('customer_id', $ids)
            ->selectRaw('customer_id, SUM(amount) s')->groupBy('customer_id')->pluck('s', 'customer_id');
        $oldestDue = Sale::whereIn('customer_id', $ids)->whereIn('status', ['confirmed', 'partial'])
            ->where('due_amount', '>', 0.01)
            ->selectRaw('customer_id, MIN(sale_date) d')->groupBy('customer_id')->pluck('d', 'customer_id');

        // ---- Orders -----------------------------------------------------
        $saleDates = Sale::whereIn('customer_id', $ids)->where('status', '!=', 'cancelled')
            ->orderByDesc('sale_date')->get(['customer_id', 'sale_date'])
            ->groupBy('customer_id')
            ->map(fn ($rows) => $rows->map(fn ($r) => Carbon::parse($r->sale_date)->startOfDay())
                ->unique(fn ($d) => $d->toDateString())->values()->take(8));

        // ---- What happened (for done-today and kept promises) -----------
        $lastPaymentAt = $this->maxBy([
            SalePayment::where('status', '!=', 'rejected')->whereIn('customer_id', $ids)
                ->selectRaw('customer_id, MAX(created_at) t')->groupBy('customer_id')->pluck('t', 'customer_id'),
            CustomerPayment::whereIn('customer_id', $ids)
                ->selectRaw('customer_id, MAX(created_at) t')->groupBy('customer_id')->pluck('t', 'customer_id'),
        ]);
        $lastSaleAt = Sale::whereIn('customer_id', $ids)->where('status', '!=', 'cancelled')
            ->selectRaw('customer_id, MAX(created_at) t')->groupBy('customer_id')->pluck('t', 'customer_id')
            ->map(fn ($t) => Carbon::parse($t));

        // ---- Stop requests: a pending one hides the customer from orders -
        $stopRequests = CustomerStopRequest::where('agent_id', $agent->id)->whereIn('customer_id', $ids)
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere('reviewed_at', '>=', $now->copy()->subDays(14)))
            ->orderByDesc('id')->get();
        $this->stopPending = $stopRequests->where('status', 'pending')->pluck('customer_id')->flip();

        // ---- The agent's answers: latest per customer+kind, plus history -
        $followups = CustomerFollowup::where('agent_id', $agent->id)->whereIn('customer_id', $ids)
            ->orderByDesc('id')->get()
            ->groupBy(fn ($f) => $f->customer_id . '|' . $f->kind);

        $recovery = $order = $promises = [];
        $answered = $done = 0;

        foreach ($customers as $id => $customer) {
            foreach (CustomerFollowup::KINDS as $kind) {
                $fulfilledAt = $kind === 'recovery' ? ($lastPaymentAt[$id] ?? null) : ($lastSaleAt[$id] ?? null);
                $history = $followups->get($id . '|' . $kind, collect());
                $latest = $history->first();

                // Done today: a payment / sale was recorded today.
                $doneToday = $fulfilledAt && $fulfilledAt->gte($todayStart);

                // Promises made since the last payment/sale (how often put off).
                $putOffCount = $history->filter(fn ($f) => $f->outcome === 'promised'
                    && (!$fulfilledAt || $f->created_at->gt($fulfilledAt)))->count();

                if ($latest && !$doneToday) {
                    $kept = $fulfilledAt && $fulfilledAt->gte($latest->created_at);
                    if ($latest->outcome === 'promised' && !$kept) {
                        if ($latest->follow_up_at && $latest->follow_up_at->gt($todayEnd)) {
                            continue; // promised for a later day: hidden until then
                        }
                        $promises[] = $this->item($customer, $kind, $stats, $pending, $oldestDue, $saleDates, $now, $settings) + [
                            'promise' => [
                                'id' => $latest->id,
                                'follow_up_at' => optional($latest->follow_up_at)->toIso8601String(),
                                'has_time' => (bool) $latest->has_time,
                                'amount' => $latest->promised_amount !== null ? (float) $latest->promised_amount : null,
                                'note' => $latest->note,
                                'is_broken' => $latest->follow_up_at && $latest->follow_up_at->lt($todayStart),
                                'made_at' => $latest->created_at->toIso8601String(),
                            ],
                            'put_off_count' => $putOffCount,
                        ];
                        continue;
                    }
                    if ($latest->outcome !== 'promised' && $latest->created_at->gte($todayStart)) {
                        $answered++; // shop closed / refused / other - answered for today
                        continue;
                    }
                }

                $item = $this->item($customer, $kind, $stats, $pending, $oldestDue, $saleDates, $now, $settings);
                $item['put_off_count'] = $putOffCount;
                $item['last_answer'] = $latest ? [
                    'outcome' => $latest->outcome,
                    'reason' => $latest->reason,
                    'note' => $latest->note,
                    'at' => $latest->created_at->toIso8601String(),
                ] : null;

                if ($kind === 'recovery') {
                    $owes = $item['outstanding'] > 0.01;
                    $dueLongEnough = $item['oldest_due_days'] === null
                        || $item['oldest_due_days'] >= ($customer->credit_days > 0 ? (int) $customer->credit_days : $settings['recovery_after_days']);
                    if ($doneToday) {
                        $done++; // collected today (even if that cleared the balance)
                    } elseif ($owes && $dueLongEnough) {
                        $recovery[] = $item;
                    }
                } else {
                    if (!$customer->is_active || isset($this->stopPending[$id])) {
                        continue;
                    }
                    if ($doneToday) {
                        $done++;
                    } elseif ($item['days_since_order'] >= $item['expected_gap']) {
                        $order[] = $item;
                    }
                }
            }
        }

        usort($recovery, fn ($a, $b) => [$b['oldest_due_days'] ?? 0, $b['outstanding']] <=> [$a['oldest_due_days'] ?? 0, $a['outstanding']]);
        // Recently lapsed first (easiest to win back); long-dormant customers
        // sink to the bottom instead of burying the list.
        usort($order, fn ($a, $b) => ($a['days_since_order'] / $a['expected_gap']) <=> ($b['days_since_order'] / $b['expected_gap']));
        usort($promises, fn ($a, $b) => [$b['promise']['is_broken'], $a['promise']['follow_up_at']] <=> [$a['promise']['is_broken'], $b['promise']['follow_up_at']]);

        return [
            'summary' => $this->summary($recovery, $order, $promises, $answered, $done) + ['stop_pending' => $this->stopPending->count()],
            'recovery' => $recovery,
            'order' => $order,
            'promises' => $promises,
            'stop_requests' => $stopRequests->map(fn ($r) => [
                'id' => $r->id,
                'customer_id' => $r->customer_id,
                'customer_name' => $customers[$r->customer_id]->name ?? null,
                'reason' => $r->reason,
                'note' => $r->note,
                'status' => $r->status,
                'review_note' => $r->review_note,
                'created_at' => $r->created_at->toIso8601String(),
                'reviewed_at' => optional($r->reviewed_at)->toIso8601String(),
            ])->values()->all(),
            'settings' => $settings,
        ];
    }

    /**
     * Saves a build() result as the agent's list for $date (agent_task_
     * snapshots), so the admin report can later show who was on it and never
     * answered. Idempotent: a customer already saved for that day is skipped
     * (unique key), so running it twice adds nothing.
     */
    public function snapshot(User $agent, array $list, Carbon $date): int
    {
        $day = $date->toDateString();
        $at = now();
        $rows = [];
        foreach (['recovery', 'order', 'promises'] as $tab) {
            foreach ($list[$tab] ?? [] as $item) {
                $rows[] = [
                    'snapshot_date' => $day,
                    'agent_id' => $agent->id,
                    'customer_id' => $item['customer']['id'],
                    'kind' => $item['kind'],
                    'is_promise' => $tab === 'promises',
                    'is_broken' => $tab === 'promises' && !empty($item['promise']['is_broken']),
                    'outstanding' => max(0, (float) ($item['outstanding'] ?? 0)),
                    'created_at' => $at,
                ];
            }
        }
        $saved = 0;
        foreach (array_chunk($rows, 200) as $chunk) {
            $saved += AgentTaskSnapshot::insertOrIgnore($chunk);
        }
        return $saved;
    }

    /**
     * An agent asks for a customer to be stopped. Nothing changes on the
     * customer until an admin approves it (Admin\ApprovalController).
     * Ownership, "already inactive" and "already pending" are checked in the
     * controller.
     */
    public function requestStop(User $agent, Customer $customer, string $reason, string $note): CustomerStopRequest
    {
        return CustomerStopRequest::create([
            'customer_id' => $customer->id,
            'agent_id' => $agent->id,
            'reason' => $reason,
            'note' => $note,
            'status' => 'pending',
        ]);
    }

    /**
     * Saves an agent's answer for one customer. Validation (who owns the
     * customer, allowed values, date window) happens in the controller.
     */
    public function respond(User $agent, Customer $customer, array $data): CustomerFollowup
    {
        $followUpAt = null;
        $hasTime = false;
        if ($data['outcome'] === 'promised') {
            $hasTime = !empty($data['follow_up_time']);
            $followUpAt = Carbon::parse($data['follow_up_date'] . ' ' . ($hasTime ? $data['follow_up_time'] : '00:00'));
        }

        return CustomerFollowup::create([
            'agent_id' => $agent->id,
            'customer_id' => $customer->id,
            'kind' => $data['kind'],
            'outcome' => $data['outcome'],
            'follow_up_at' => $followUpAt,
            'has_time' => $hasTime,
            'promised_amount' => $data['outcome'] === 'promised' && !empty($data['promised_amount']) ? $data['promised_amount'] : null,
            'reason' => $data['reason'] ?? null,
            'note' => $data['note'] ?? null,
        ]);
    }

    private function item(Customer $customer, string $kind, Collection $stats, Collection $pending, Collection $oldestDue, Collection $saleDates, Carbon $now, array $settings): array
    {
        $id = $customer->id;
        $outstanding = round((float) ($stats[$id]['balance'] ?? 0) - (float) ($pending[$id] ?? 0), 2);
        $oldest = isset($oldestDue[$id]) ? (int) Carbon::parse($oldestDue[$id])->startOfDay()->diffInDays($now->copy()->startOfDay()) : null;

        $dates = $saleDates[$id] ?? collect();
        $last = $dates->first();
        $since = (int) ($last ?? $customer->created_at->copy()->startOfDay())->diffInDays($now->copy()->startOfDay());

        // Usual gap between orders: needs 3+ distinct order days.
        $expected = $settings['order_gap_days'];
        $personal = false;
        if ($dates->count() >= 3) {
            $gaps = [];
            for ($i = 0; $i < $dates->count() - 1; $i++) {
                $gaps[] = $dates[$i + 1]->diffInDays($dates[$i]);
            }
            $expected = (int) min(30, max(3, round(array_sum($gaps) / count($gaps) * 1.5)));
            $personal = true;
        }

        return [
            'kind' => $kind,
            'customer' => [
                'id' => $id,
                'code' => $customer->code,
                'name' => $customer->name,
                'phone' => $customer->phone ?: $customer->mobile,
                'address' => $customer->address,
                'city' => $customer->city,
                'is_active' => (bool) $customer->is_active,
                'stop_pending' => isset($this->stopPending[$id]),
            ],
            'outstanding' => $outstanding,
            'pending_payments' => round((float) ($pending[$id] ?? 0), 2),
            'oldest_due_days' => $oldest,
            'last_order_date' => $last?->toDateString(),
            'days_since_order' => $since,
            'expected_gap' => $expected,
            'expected_gap_is_personal' => $personal,
        ];
    }

    private function summary(array $recovery, array $order, array $promises, int $answered, int $done): array
    {
        return [
            'recovery' => count($recovery),
            'order' => count($order),
            'promises' => count($promises),
            'broken' => count(array_filter($promises, fn ($p) => $p['promise']['is_broken'])),
            'answered_today' => $answered,
            'done_today' => $done,
            'pending_total' => count($recovery) + count($order) + count($promises),
        ];
    }

    /** Latest timestamp per customer across several [customer_id => time] maps. */
    private function maxBy(array $maps): Collection
    {
        $out = collect();
        foreach ($maps as $map) {
            foreach ($map as $id => $t) {
                $t = Carbon::parse($t);
                if (!isset($out[$id]) || $t->gt($out[$id])) {
                    $out[$id] = $t;
                }
            }
        }
        return $out;
    }
}
