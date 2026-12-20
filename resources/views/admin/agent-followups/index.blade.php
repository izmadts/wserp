@extends('layouts.admin')

@section('title', 'Agent Follow-ups')
@section('page-title', 'Agent Follow-ups')

@php
    $outcomeLabels = ['promised' => 'Promised / later', 'shop_closed' => 'Shop closed', 'refused' => 'Refused', 'other' => 'Other'];
    $reasonLabels = [
        'has_stock' => 'Still has stock', 'competitor' => 'Buys from competitor', 'rates' => 'Rates too high',
        'quality' => 'Quality complaint', 'no_money' => 'No money now', 'owner_away' => 'Owner not there', 'other' => 'Other',
    ];
    $statusBadge = [
        'kept' => ['Kept', 'bg-green-100 text-green-800'],
        'postponed' => ['Postponed', 'bg-yellow-100 text-yellow-800'],
        'broken' => ['Broken', 'bg-red-100 text-red-800'],
        'open' => ['Open', 'bg-blue-100 text-blue-800'],
    ];
@endphp

@section('content')
<div class="space-y-6">
    <div class="bg-white rounded-xl shadow-card p-4">
        <form method="GET" action="{{ route('admin.agents.followups') }}" class="flex flex-wrap items-end gap-3">
            <div>
                <label class="block text-xs text-gray-500 mb-1">From</label>
                <input type="date" name="from" value="{{ $filters['from'] }}" class="px-3 py-2 border border-gray-300 rounded-lg">
            </div>
            <div>
                <label class="block text-xs text-gray-500 mb-1">To</label>
                <input type="date" name="to" value="{{ $filters['to'] }}" class="px-3 py-2 border border-gray-300 rounded-lg">
            </div>
            <div>
                <label class="block text-xs text-gray-500 mb-1">Agent</label>
                <select name="agent_id" class="px-3 py-2 border border-gray-300 rounded-lg">
                    <option value="">All agents</option>
                    @foreach($agents as $a)
                    <option value="{{ $a->id }}" @selected((int) $filters['agent_id'] === (int) $a->id)>{{ $a->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs text-gray-500 mb-1">Type</label>
                <select name="kind" class="px-3 py-2 border border-gray-300 rounded-lg">
                    <option value="">Recovery + Order</option>
                    <option value="recovery" @selected($filters['kind'] === 'recovery')>Recovery</option>
                    <option value="order" @selected($filters['kind'] === 'order')>Order</option>
                </select>
            </div>
            <div>
                <label class="block text-xs text-gray-500 mb-1">Answer</label>
                <select name="outcome" class="px-3 py-2 border border-gray-300 rounded-lg">
                    <option value="">All answers</option>
                    @foreach($outcomeLabels as $k => $l)
                    <option value="{{ $k }}" @selected($filters['outcome'] === $k)>{{ $l }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs text-gray-500 mb-1">Promise</label>
                <select name="promise_status" class="px-3 py-2 border border-gray-300 rounded-lg">
                    <option value="">Any</option>
                    @foreach($statusBadge as $k => $b)
                    <option value="{{ $k }}" @selected($filters['promise_status'] === $k)>{{ $b[0] }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="px-6 py-2 bg-blue-600 text-white rounded-lg font-medium hover:bg-blue-700">
                <i class="fas fa-filter mr-1"></i> Filter
            </button>
        </form>
        <p class="text-xs text-gray-400 mt-3">Answers agents gave in the Sale Agent app's "Aaj ka Kaam" list (at most 92 days at a time). A promise is <b>kept</b> if a payment (recovery) or sale (order) was recorded before the agent's next answer on that customer, <b>postponed</b> if the agent answered again first, <b>broken</b> if its day passed with neither, and <b>open</b> if its day has not come yet.</p>
    </div>

    <div class="bg-white rounded-xl shadow-card overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-200">
            <span class="text-sm font-medium text-gray-700"><i class="fas fa-user-tie text-gray-400 mr-2"></i> By Agent</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50">
                    <tr class="text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                        <th class="py-3 px-4">Agent</th>
                        <th class="py-3 px-4 text-right">Answers</th>
                        <th class="py-3 px-4 text-right">Promises</th>
                        <th class="py-3 px-4 text-right">Kept</th>
                        <th class="py-3 px-4 text-right">Postponed</th>
                        <th class="py-3 px-4 text-right">Broken</th>
                        <th class="py-3 px-4 text-right">Open</th>
                        <th class="py-3 px-4 text-right">Shop closed</th>
                        <th class="py-3 px-4 text-right">Refused</th>
                        <th class="py-3 px-4 text-right">Stop requests</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($summary as $s)
                    <tr class="hover:bg-gray-50">
                        <td class="py-3 px-4 font-medium">{{ $s['agent'] }}</td>
                        <td class="py-3 px-4 text-right">{{ $s['total'] }}</td>
                        <td class="py-3 px-4 text-right">{{ $s['promised'] }}</td>
                        <td class="py-3 px-4 text-right text-green-600 font-medium">{{ $s['kept'] }}</td>
                        <td class="py-3 px-4 text-right text-yellow-700">{{ $s['postponed'] }}</td>
                        <td class="py-3 px-4 text-right text-red-600 font-medium">{{ $s['broken'] }}</td>
                        <td class="py-3 px-4 text-right text-gray-500">{{ $s['open'] }}</td>
                        <td class="py-3 px-4 text-right">{{ $s['shop_closed'] }}</td>
                        <td class="py-3 px-4 text-right">{{ $s['refused'] }}</td>
                        <td class="py-3 px-4 text-right">{{ $s['stop_requests'] }}@if($s['stop_requests']) <span class="text-xs text-gray-400">({{ $s['stop_approved'] }} approved)</span>@endif</td>
                    </tr>
                    @empty
                    <tr><td colspan="10" class="text-center py-10 text-gray-400">No answers in this period</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-card overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-200">
            <span class="text-sm font-medium text-gray-700"><i class="fas fa-list text-gray-400 mr-2"></i> All Answers</span>
            <span class="ml-2 text-sm text-gray-500">{{ $rows->total() }}</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50">
                    <tr class="text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                        <th class="py-3 px-4">When</th>
                        <th class="py-3 px-4">Agent</th>
                        <th class="py-3 px-4">Customer</th>
                        <th class="py-3 px-4">Type</th>
                        <th class="py-3 px-4">Answer</th>
                        <th class="py-3 px-4">Details</th>
                        <th class="py-3 px-4">Promise</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($rows as $r)
                    <tr class="hover:bg-gray-50 align-top">
                        <td class="py-3 px-4 text-gray-500 whitespace-nowrap">{{ $r->created_at->format('d-m-Y H:i') }}</td>
                        <td class="py-3 px-4">{{ $r->agent->name ?? '-' }}</td>
                        <td class="py-3 px-4">
                            @if($r->customer)
                            <a href="{{ route('admin.customers.show', $r->customer) }}" class="text-blue-600 hover:underline">{{ $r->customer->name }}</a>
                            <span class="block text-xs text-gray-400">{{ $r->customer->code }}{{ $r->customer->city ? ' · ' . $r->customer->city : '' }}</span>
                            @else - @endif
                        </td>
                        <td class="py-3 px-4">{{ $r->kind === 'recovery' ? 'Recovery' : 'Order' }}</td>
                        <td class="py-3 px-4">{{ $outcomeLabels[$r->outcome] ?? $r->outcome }}</td>
                        <td class="py-3 px-4 text-gray-600">
                            @if($r->outcome === 'promised' && $r->follow_up_at)
                                For {{ $r->follow_up_at->format($r->has_time ? 'd-m-Y H:i' : 'd-m-Y') }}
                                @if($r->promised_amount) · Rs. {{ number_format($r->promised_amount, 2) }}@endif
                            @endif
                            @if($r->reason)<span class="block">{{ $reasonLabels[$r->reason] ?? $r->reason }}</span>@endif
                            @if($r->note)<span class="block text-xs text-gray-500">{{ $r->note }}</span>@endif
                        </td>
                        <td class="py-3 px-4">
                            @if($r->promise_status)
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium {{ $statusBadge[$r->promise_status][1] }}">{{ $statusBadge[$r->promise_status][0] }}</span>
                            @else <span class="text-gray-300">-</span> @endif
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="7" class="text-center py-10 text-gray-400">No answers in this period</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($rows->hasPages())
        <div class="px-6 py-4 border-t border-gray-200">{{ $rows->links() }}</div>
        @endif
    </div>
</div>
@endsection
