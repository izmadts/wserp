<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An agent's request to stop (deactivate) a customer, decided by an admin in
 * Pending Approvals. See the migration for the rules.
 */
class CustomerStopRequest extends Model
{
    public const REASONS = [
        'closed_permanently' => 'Shop closed permanently',
        'moved' => 'Moved / shifted elsewhere',
        'competitor' => 'Buys from a competitor',
        'bad_payer' => 'Does not pay',
        'not_interested' => 'Not interested any more',
        'other' => 'Other',
    ];

    protected $fillable = [
        'customer_id', 'agent_id', 'reason', 'note', 'status',
        'reviewed_by', 'reviewed_at', 'review_note',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function getReasonLabelAttribute(): string
    {
        return self::REASONS[$this->reason] ?? $this->reason;
    }
}
