<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One customer on an agent's morning "Aaj ka Kaam" list. See the migration.
 */
class AgentTaskSnapshot extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'snapshot_date', 'agent_id', 'customer_id', 'kind', 'is_promise', 'is_broken', 'outstanding',
    ];

    protected $casts = [
        'snapshot_date' => 'date',
        'is_promise' => 'boolean',
        'is_broken' => 'boolean',
        'outstanding' => 'decimal:2',
    ];

    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
