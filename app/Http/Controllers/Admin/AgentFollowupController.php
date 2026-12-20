<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CustomerFollowup;
use App\Models\CustomerPayment;
use App\Models\CustomerStopRequest;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Agent Follow-ups: what agents answered in the Sale Agent app's "Aaj ka
 * Kaam" list (promises, shop closed, refused...) and whether each promise
 * was kept - read-only, built from customer_followups. A promise counts as
 * kept once a payment (recovery) or sale (order) for that customer was
 * recorded at or after the promise was made - the same rule
 * App\Services\AgentTaskService uses for the app.
 */
class AgentFollowupController extends Controller
{
    private const MAX_DAYS = 92;

    public function index(Request $request)
    {
        $to = $request->filled('to') ? Carbon::parse($request->to)->endOfDay() : now()->endOfDay();
        $from = $request->filled('from') ? Carbon::parse($request->from)->startOfDay() : $to->copy()->subDays(29)->startOfDay();
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            $from = $to->copy()->subDays(self::MAX_DAYS)->startOfDay();
        }

        $agentId = $request->filled('agent_id') ? (int) $request->agent_id : null;
        $kind = in_array($request->kind, CustomerFollowup::KINDS, true) ? $request->kind : null;
        $outcome = in_array($request->outcome, CustomerFollowup::OUTCOMES, true) ? $request->outcome : null;
        $promiseStatus = in_array($request->promise_status, ['kept', 'postponed', 'broken', 'open'], true) ? $request->promise_status : null;

        $rows = CustomerFollowup::with('customer:id,code,name,city', 'agent:id,name')
            ->whereBetween('created_at', [$from, $to])
            ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
            ->when($kind, fn ($q) => $q->where('kind', $kind))
            ->when($outcome, fn ($q) => $q->where('outcome', $outcome))
            ->orderByDesc('id')
            ->get();

        $this->tagPromises($rows);
        if ($promiseStatus) {
            $rows = $rows->where('promise_status', $promiseStatus)->values();
        }

        // Per-agent totals over the whole filtered set (not just this page).
        $stops = CustomerStopRequest::whereBetween('created_at', [$from, $to])
            ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
            ->get(['agent_id', 'status'])
            ->groupBy('agent_id');

        $summary = $rows->groupBy('agent_id')->map(function (Collection $r, $id) use ($stops) {
            $s = $stops->get($id, collect());
            return [
                'agent' => $r->first()->agent->name ?? ('#' . $id),
                'total' => $r->count(),
                'promised' => $r->where('outcome', 'promised')->count(),
                'kept' => $r->where('promise_status', 'kept')->count(),
                'broken' => $r->where('promise_status', 'broken')->count(),
                'postponed' => $r->where('promise_status', 'postponed')->count(),
                'open' => $r->where('promise_status', 'open')->count(),
                'shop_closed' => $r->where('outcome', 'shop_closed')->count(),
                'refused' => $r->where('outcome', 'refused')->count(),
                'other' => $r->where('outcome', 'other')->count(),
                'stop_requests' => $s->count(),
                'stop_approved' => $s->where('status', 'approved')->count(),
            ];
        })->sortByDesc('total')->values();

        $perPage = 50;
        $page = max(1, (int) $request->get('page', 1));
        $paged = new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        $agents = User::where('role', 'sales_agent')->orderBy('name')->get(['id', 'name']);

        return view('admin.agent-followups.index', [
            'rows' => $paged,
            'summary' => $summary,
            'agents' => $agents,
            'filters' => [
                'from' => $from->toDateString(), 'to' => $to->toDateString(), 'agent_id' => $agentId,
                'kind' => $kind, 'outcome' => $outcome, 'promise_status' => $promiseStatus,
            ],
        ]);
    }

    /**
     * Sets promise_status on each row: kept | postponed | broken | open, or
     * null for non-promise answers. A promise is judged only up to the
     * agent's next answer on the same customer+kind: a payment/sale in that
     * window keeps it; a newer answer before that means it was postponed.
     */
    private function tagPromises(Collection $rows): void
    {
        $promised = $rows->where('outcome', 'promised');
        $rows->each(fn ($r) => $r->promise_status = null);
        if ($promised->isEmpty()) {
            return;
        }
        $ids = $promised->pluck('customer_id')->unique()->values()->all();
        $since = $promised->min('created_at');

        // Every answer on these customers since the oldest promise, to find
        // each promise's next answer (whatever the report filters are).
        $answers = CustomerFollowup::whereIn('customer_id', $ids)->where('created_at', '>=', $since)
            ->orderBy('created_at')->orderBy('id')->get(['id', 'customer_id', 'kind', 'created_at'])
            ->groupBy(fn ($f) => $f->customer_id . '|' . $f->kind);

        $times = fn ($query) => $query->whereIn('customer_id', $ids)->where('created_at', '>=', $since)
            ->get(['customer_id', 'created_at'])->groupBy('customer_id')
            ->map(fn ($g) => $g->pluck('created_at')->map(fn ($t) => Carbon::parse($t)));
        $paid = $times(SalePayment::where('status', '!=', 'rejected'));
        foreach ($times(CustomerPayment::query()) as $cid => $list) {
            $paid[$cid] = ($paid[$cid] ?? collect())->merge($list);
        }
        $sold = $times(Sale::where('status', '!=', 'cancelled'));
        $todayStart = now()->startOfDay();

        foreach ($promised as $r) {
            $next = $answers->get($r->customer_id . '|' . $r->kind, collect())
                ->first(fn ($f) => $f->created_at->gt($r->created_at) || ($f->created_at->eq($r->created_at) && $f->id > $r->id));
            $events = ($r->kind === 'recovery' ? $paid : $sold)[$r->customer_id] ?? collect();
            $kept = $events->contains(fn ($t) => $t->gte($r->created_at) && (!$next || $t->lt($next->created_at)));

            $r->promise_status = match (true) {
                $kept => 'kept',
                (bool) $next => 'postponed',
                $r->follow_up_at && $r->follow_up_at->lt($todayStart) => 'broken',
                default => 'open',
            };
        }
    }
}
