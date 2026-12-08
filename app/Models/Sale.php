<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Sale extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'invoice_no', 'customer_id', 'agent_id', 'source', 'sale_date', 'due_date',
        'payment_term', 'status', 'sub_total', 'discount', 'discount_type',
        'tax', 'shipping_cost', 'packing_cost', 'total_amount', 'commission_amount',
        'commission_paid_amount', 'commission_due_amount', 'recovery_percentage',
        'is_commission_held', 'commission_hold_reason',
        'paid_amount', 'due_amount', 'refunded_amount', 'notes', 'created_by',
        'approved_by', 'approved_at',
    ];

    protected $casts = [
        'sale_date' => 'date',
        'due_date' => 'date',
        'sub_total' => 'decimal:2',
        'discount' => 'decimal:2',
        'tax' => 'decimal:2',
        'shipping_cost' => 'decimal:2',
        'packing_cost' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'commission_amount' => 'decimal:2',
        'commission_paid_amount' => 'decimal:2',
        'commission_due_amount' => 'decimal:2',
        'recovery_percentage' => 'decimal:2',
        'is_commission_held' => 'boolean',
        'paid_amount' => 'decimal:2',
        'due_amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'approved_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($sale) {
            if (empty($sale->invoice_no)) {
                // Temporary placeholder, unique on its own - swapped for the
                // pretty id-based number right after insert (see created()
                // below). Avoids the collision window a timestamp-only
                // scheme has when two sales land in the same second.
                $sale->invoice_no = 'SA-TMP-' . (string) Str::uuid();
            }
            $sale->calculateTotals();
        });

        static::created(function ($sale) {
            if (str_starts_with($sale->invoice_no, 'SA-TMP-')) {
                $sale->invoice_no = 'SA-' . $sale->created_at->format('ymd') . '-' . str_pad($sale->id, 5, '0', STR_PAD_LEFT);
                $sale->saveQuietly();
            }
        });

        static::updating(function ($sale) {
            $sale->calculateTotals();
        });
    }

    public function calculateTotals()
    {
        $discountAmount = $this->discount_type == 'percentage'
            ? ($this->sub_total * $this->discount / 100)
            : $this->discount;

        $this->total_amount = $this->sub_total - $discountAmount + $this->tax + $this->shipping_cost + ($this->packing_cost ?? 0);
        // refunded_amount defaults to 0 in the database but isn't
        // necessarily set on the in-memory model yet the first time this
        // runs (creating() fires before the insert) - null-coalesce so a
        // brand-new sale doesn't compute due_amount against null.
        $this->due_amount = $this->total_amount - $this->paid_amount - $this->creditReturnedAmount();
    }

    /**
     * Returns settled as 'credit', i.e. the ones that reduce what the
     * customer owes (SalesReturn::reverseAccounting credits Receivable 1040
     * for them). A cash/bank/cheque refund hands money back instead: the
     * goods come back AND the customer gets their money, so what's still
     * due doesn't change. Same rule as Customer::getTotalReturnedAttribute().
     * refunded_amount keeps the total of ALL returns, for display.
     */
    public function creditReturnedAmount(?int $excludeReturnId = null): float
    {
        if (!$this->exists) {
            return 0.0;
        }

        return (float) SalesReturn::where('sale_id', $this->id)
            ->where('refund_method', 'credit')
            ->when($excludeReturnId, fn ($q) => $q->where('id', '!=', $excludeReturnId))
            ->sum('total_amount');
    }

    /**
     * The one place due_amount/status are derived (payments, payment
     * reversal, returns, reopen call this). Doesn't save.
     *
     * Status is only re-derived for a posted sale (confirmed/partial/paid)
     * unless $alwaysSetStatus - applyPaymentEffects()/reversePayment() have
     * always set it unconditionally, so they keep doing that.
     *
     * Before this, a payment made AFTER a credit return recomputed due as
     * total - paid, adding the returned amount back.
     */
    public function refreshDueAndStatus(bool $alwaysSetStatus = false, ?int $excludeReturnId = null): void
    {
        // $excludeReturnId: a return being deleted still exists while its
        // deleting hook runs, so it must be left out explicitly.
        $this->due_amount = round((float) $this->total_amount - (float) $this->paid_amount - $this->creditReturnedAmount($excludeReturnId), 2);

        if ($alwaysSetStatus || in_array($this->status, ['confirmed', 'partial', 'paid'])) {
            $this->status = $this->due_amount <= 0.01
                ? 'paid'
                : ((float) $this->paid_amount > 0.01 ? 'partial' : 'confirmed');
        }
    }

    /**
     * Recompute recovery_percentage (paid_amount / total_amount) on the
     * in-memory model. Callers are expected to ->save() afterward - this
     * doesn't persist by itself so it composes with addPayment()-style flows
     * that set several fields before one final save.
     */
    public function updateRecoveryPercentage()
    {
        $this->recovery_percentage = $this->total_amount > 0
            ? round(($this->paid_amount / $this->total_amount) * 100, 2)
            : 0;

        return $this->recovery_percentage;
    }

    // Accessors
    //
    // Missing until now - every other status-bearing model in this app
    // (Expense, MoneyTransfer, LuckyDrawCampaign, ...) has these, but Sale
    // never did. resources/views/admin/sales/index.blade.php and the agent
    // equivalent already reference $sale->status_label/status_color, so the
    // status badge on every sales list has been rendering blank this whole
    // time - not a template bug, a missing accessor.
    public function getStatusLabelAttribute()
    {
        $labels = [
            'draft' => 'Draft',
            'confirmed' => 'Confirmed',
            'partial' => 'Partial',
            'paid' => 'Paid',
            'cancelled' => 'Cancelled',
        ];
        return $labels[$this->status] ?? ucfirst($this->status);
    }

    public function getStatusColorAttribute()
    {
        $colors = [
            'draft' => 'bg-gray-100 text-gray-800',
            'confirmed' => 'bg-blue-100 text-blue-800',
            'partial' => 'bg-yellow-100 text-yellow-800',
            'paid' => 'bg-green-100 text-green-800',
            'cancelled' => 'bg-red-100 text-red-800',
        ];
        return $colors[$this->status] ?? 'bg-gray-100 text-gray-800';
    }

    // Relationships
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function items()
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments()
    {
        return $this->hasMany(SalePayment::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    // Scopes
    public function scopePending($query)
    {
        return $query->whereIn('status', ['draft', 'confirmed', 'partial']);
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'paid');
    }

    // Orders placed by a customer through the customer API, still awaiting
    // an agent/admin to confirm (which is what actually commits stock and
    // posts ledger entries - see SaleService::applyStockAndAccounting).
    public function scopePendingCustomerOrders($query)
    {
        return $query->where('source', 'customer_app')->where('status', 'draft');
    }

    // Helpers
    public function isPaid()
    {
        return $this->due_amount <= 0;
    }
    // Agent relationship should use User model
    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
}