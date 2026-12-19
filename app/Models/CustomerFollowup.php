<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An agent's answer on one customer in the app's "Aaj ka Kaam" list.
 * Rows are only ever added, never edited - see the migration and
 * App\Services\AgentTaskService.
 */
class CustomerFollowup extends Model
{
    public const KINDS = ['recovery', 'order'];
    public const OUTCOMES = ['promised', 'shop_closed', 'refused', 'other'];

    protected $fillable = [
        'agent_id', 'customer_id', 'kind', 'outcome', 'follow_up_at', 'has_time',
        'promised_amount', 'reason', 'note', 'reminded_at',
    ];

    protected $casts = [
        'follow_up_at' => 'datetime',
        'reminded_at' => 'datetime',
        'has_time' => 'boolean',
        'promised_amount' => 'decimal:2',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
}
