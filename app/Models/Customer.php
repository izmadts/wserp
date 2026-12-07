<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Sanctum\HasApiTokens;
use App\Traits\GoldenClubTrait;
use App\Traits\AccountingTrait;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

/**
 * Extends Authenticatable (not the plain Model) so a Customer can hold
 * Sanctum tokens and be resolved by $request->user() on customer API routes
 * - see App\Http\Controllers\Api\Customer\AuthController::connect(). There
 * is no password-based login: identity is established by the seller app's
 * one-time /connect call (behind the integration key), not by a customer
 * typing a password, so getAuthPassword() is never actually invoked.
 */
class Customer extends Authenticatable
{
    use SoftDeletes, HasApiTokens, GoldenClubTrait, AccountingTrait;

    protected $fillable = [
        'code',
        'referral_code',
        'name',
        'email',
        'phone',
        'mobile',
        'address',
        'city',
        'state',
        'country',
        'postal_code',
        'cnic',
        'ntn',
        'opening_balance',
        'credit_limit',
        'credit_days',
        'notes',
        'is_active',
        'created_by_agent_id',
        'is_agent_customer',
        'customer_group_id',
        'activated_at',
        'order_count',
        // Golden Club fields
        'membership_level',
        'loyalty_points',
        'lucky_draw_entries',
        'registration_source',
        'otp_verified',
        'club_join_date',
        'total_purchase',
        'lifetime_purchase',
        'last_purchase',
        'customer_rank',
        'shop_name',
        'gps_location',
        'shop_picture',
        'category',
    ];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'credit_limit' => 'decimal:2',
        'credit_days' => 'integer',
        'is_active' => 'boolean',
        'is_agent_customer' => 'boolean',
        'activated_at' => 'datetime',
        'loyalty_points' => 'decimal:2',
        'lucky_draw_entries' => 'integer',
        'otp_verified' => 'boolean',
        'club_join_date' => 'datetime',
        'total_purchase' => 'decimal:2',
        'lifetime_purchase' => 'decimal:2',
        'last_purchase' => 'datetime',
        'customer_rank' => 'integer',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($customer) {
            // Set club join date
            if (!$customer->club_join_date) {
                $customer->club_join_date = now();
            }

            // The code a customer shares to refer someone else - generated
            // up front (not after insert like `code` below) since it has
            // no dependency on the row's own id, matching the
            // Sale::invoice_no / SalesReturn::return_no random-suffix
            // pattern used elsewhere in this codebase.
            if (empty($customer->referral_code)) {
                $customer->referral_code = strtoupper(Str::random(8));
            }
        });

        // Code is generated after insert (not in creating()) so it can use
        // the row's own auto-increment id as the sequence - collision-proof
        // without a separate counter table, matching the IZM-{City}-{seq}
        // format from the Golden Club spec.
        static::created(function ($customer) {
            if (empty($customer->code)) {
                $cityCode = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $customer->city ?? ''), 0, 3));
                $cityCode = str_pad($cityCode, 3, 'X');
                $customer->code = 'IZM-' . $cityCode . '-' . str_pad($customer->id, 5, '0', STR_PAD_LEFT);
                $customer->saveQuietly();
            }
        });
    }

    // =============================================
    // RELATIONSHIPS
    // =============================================

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function salePayments()
    {
        return $this->hasMany(SalePayment::class);
    }

    // Payments received from this customer that aren't tied to any
    // specific Sale (opening-balance/advance settlements) - see makePayment().
    public function payments()
    {
        return $this->hasMany(CustomerPayment::class);
    }

    public function createdByAgent()
    {
        return $this->belongsTo(User::class, 'created_by_agent_id');
    }

    public function customerGroup()
    {
        return $this->belongsTo(CustomerGroup::class);
    }

    // =============================================
    // SCOPES
    // =============================================

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeAgentCustomers($query, $agentId)
    {
        return $query->where('created_by_agent_id', $agentId);
    }

    // =============================================
    // ACCESSORS
    // =============================================

    /**
     * Sales statuses the ledger actually recognizes as revenue/receivable
     * (see SaleService::applyStockAndAccounting). Draft sales never posted
     * anything and cancelled ones had it reversed - counting them here
     * would show money owed that doesn't exist anywhere in the books.
     */
    private const BALANCE_SALE_STATUSES = ['confirmed', 'partial', 'paid'];

    public function getTotalSalesAttribute()
    {
        return $this->sales()->whereIn('status', self::BALANCE_SALE_STATUSES)->sum('total_amount');
    }

    public function getTotalPaidAttribute()
    {
        // whereHas('sale') excludes payments whose sale has since been
        // soft-deleted - deleting a sale reverses its own accounting, but
        // a payment tied to that now-gone sale must stop counting here too.
        // approved() only: an agent-submitted payment is 'pending' until an
        // admin reviews it and never touches the ledger or the sale's
        // paid_amount before that; a 'rejected' one never will. Counting
        // them made balances drop early and stay wrong after a rejection.
        return $this->salePayments()->approved()->whereHas('sale')->sum('amount');
    }

    /**
     * Only returns settled as 'credit' reduce what the customer owes - that
     * is the one refund_method SalesReturn::reverseAccounting() posts against
     * Receivable (1040). A cash/bank/cheque refund hands the money back
     * instead: the returned goods cancel part of the sale AND the customer
     * gets that amount back, so their balance doesn't move (the ledger
     * credits Cash/Bank, not 1040). Summing sales.refunded_amount here (all
     * methods) used to show a cash refund as "Extra" credit the customer
     * never had, and kept this balance from matching account 1040.
     */
    public function getTotalReturnedAttribute()
    {
        return SalesReturn::where('refund_method', 'credit')
            ->whereHas('sale', fn ($q) => $q->where('customer_id', $this->id)->whereIn('status', self::BALANCE_SALE_STATUSES))
            ->sum('total_amount');
    }

    // Direct payments (not against any Sale) - the opening-balance /
    // advance settlements recorded via makePayment().
    public function getTotalDirectPaidAttribute()
    {
        return $this->payments()->sum('amount') ?? 0;
    }

    public function getBalanceAttribute()
    {
        return $this->opening_balance + $this->total_sales - $this->total_paid - $this->total_returned - $this->total_direct_paid;
    }

    /**
     * Ledger figures for EVERY customer in five grouped queries, keyed by
     * customer id - what the Customers list needs to show balance / sales /
     * last activity for hundreds of rows without the 4+ queries per row that
     * reading $customer->balance in a loop costs.
     *
     * 'balance' here MUST stay identical to getBalanceAttribute() above (same
     * statuses, same whereHas('sale') exclusion of payments on deleted
     * sales) so the list, the customer page and the receivable report never
     * disagree. If the balance rules change, change both, then re-check that
     * ledgerStats()[$id]['balance'] equals $customer->balance for every row.
     *
     * 'last_activity' is the newest invoice (any status but cancelled) or
     * payment (any status but rejected) date, or null if there never was one.
     */
    public static function ledgerStats(): \Illuminate\Support\Collection
    {
        $sales = Sale::whereIn('status', self::BALANCE_SALE_STATUSES)
            ->selectRaw('customer_id, SUM(total_amount) AS total_sales')
            ->groupBy('customer_id')->get()->keyBy('customer_id');

        // Same rule as getTotalReturnedAttribute(): credit-settled returns
        // only, grouped by the SALE's customer (both soft-delete aware).
        $returned = SalesReturn::where('sales_returns.refund_method', 'credit')
            ->join('sales', 'sales.id', '=', 'sales_returns.sale_id')
            ->whereNull('sales.deleted_at')
            ->whereIn('sales.status', self::BALANCE_SALE_STATUSES)
            ->selectRaw('sales.customer_id AS customer_id, SUM(sales_returns.total_amount) AS total_returned')
            ->groupBy('sales.customer_id')->pluck('total_returned', 'customer_id');

        $paid = SalePayment::approved()->whereHas('sale')
            ->selectRaw('customer_id, SUM(amount) AS total_paid')
            ->groupBy('customer_id')->pluck('total_paid', 'customer_id');

        $direct = CustomerPayment::selectRaw('customer_id, SUM(amount) AS total_direct_paid')
            ->groupBy('customer_id')->pluck('total_direct_paid', 'customer_id');

        $lastSale = Sale::where('status', '!=', 'cancelled')
            ->selectRaw('customer_id, MAX(sale_date) AS d')
            ->groupBy('customer_id')->pluck('d', 'customer_id');

        $lastPayment = SalePayment::where('status', '!=', 'rejected')->whereHas('sale')
            ->selectRaw('customer_id, MAX(payment_date) AS d')
            ->groupBy('customer_id')->pluck('d', 'customer_id');

        $lastDirect = CustomerPayment::selectRaw('customer_id, MAX(payment_date) AS d')
            ->groupBy('customer_id')->pluck('d', 'customer_id');

        return static::query()->pluck('opening_balance', 'id')->map(function ($opening, $id) use ($sales, $returned, $paid, $direct, $lastSale, $lastPayment, $lastDirect) {
            $totalSales = (float) ($sales[$id]->total_sales ?? 0);
            $totalReturned = (float) ($returned[$id] ?? 0);
            $totalPaid = (float) ($paid[$id] ?? 0);
            $totalDirect = (float) ($direct[$id] ?? 0);

            $dates = array_filter([$lastSale[$id] ?? null, $lastPayment[$id] ?? null, $lastDirect[$id] ?? null]);
            $last = $dates ? \Carbon\Carbon::parse(max($dates)) : null;

            return [
                'total_sales' => $totalSales,
                'total_paid' => $totalPaid + $totalDirect,
                'total_returned' => $totalReturned,
                'balance' => round((float) $opening + $totalSales - $totalPaid - $totalReturned - $totalDirect, 2),
                'last_activity' => $last,
            ];
        });
    }

    // Balance is a receivable: positive = customer still owes us, negative
    // = customer has paid more than they owed (an advance/credit in their
    // favor). Labeled distinctly so "Rs. 0.00" and "overpaid" aren't
    // visually indistinguishable (both currently render green).
    public function getFormattedBalanceAttribute()
    {
        $balance = (float) $this->balance;
        if ($balance < 0) {
            return '+Rs. ' . number_format(abs($balance), 2) . ' (Extra)';
        }
        return 'Rs. ' . number_format($balance, 2);
    }

    public function getFormattedOpeningBalanceAttribute()
    {
        return 'Rs. ' . number_format($this->opening_balance, 2);
    }

    public function getFormattedCreditLimitAttribute()
    {
        return 'Rs. ' . number_format($this->credit_limit, 2);
    }

    public function getIsNewCustomerAttribute()
    {
        // New customer if active and has at least 3 orders
        return $this->is_active && $this->order_count >= 3;
    }

    public function getNewCustomerBonusEligibleAttribute()
    {
        return $this->is_active && $this->order_count >= 3 && $this->is_agent_customer;
    }
// Add relationships for Golden Club
    public function loyaltyTransactions()
    {
        return $this->hasMany(LoyaltyTransaction::class);
    }

    public function luckyDrawEntries()
    {
        return $this->hasMany(LuckyDrawEntry::class);
    }

    public function redeemedRewards()
    {
        return $this->hasMany(RedeemedReward::class);
    }

    public function referrals()
    {
        return $this->hasMany(CustomerReferral::class);
    }

    // =============================================
    // HELPER METHODS
    // =============================================

    public function incrementOrderCount()
    {
        $this->order_count++;
        $this->save();
        return $this;
    }

    public function activate()
    {
        $this->is_active = true;
        $this->activated_at = now();
        $this->save();
        return $this;
    }
    public function notifications()
    {
        return $this->hasMany(CustomerNotification::class);
    }

    public function unreadNotifications()
    {
        return $this->hasMany(CustomerNotification::class)->where('is_read', false);
    }

    /**
     * Post this customer's opening_balance to the general ledger as a real
     * receivable (Dr Accounts Receivable 1040 / Cr Opening Balance Equity
     * 3020), mirroring Supplier::postOpeningBalance() /
     * Product::postOpeningStock(). Idempotent: re-posts only if the amount
     * changed, and removes the entry entirely if opening_balance is
     * reduced to zero.
     */
    public function postOpeningBalance()
    {
        $amount = round((float) $this->opening_balance, 2);

        $existing = JournalEntry::where('reference_type', 'customer_opening')
            ->where('reference_id', $this->id)
            ->where('type', 'debit')
            ->first();

        if ($existing && (float) $existing->amount === $amount) {
            return;
        }

        JournalEntry::where('reference_type', 'customer_opening')
            ->where('reference_id', $this->id)
            ->delete();

        if ($amount <= 0) {
            return;
        }

        $receivableAccount = Account::where('code', '1040')->first();
        $equityAccount = Account::where('code', '3020')->first();

        if (!$receivableAccount || !$equityAccount) {
            return;
        }

        $this->postDoubleEntry([
            [
                'account_id' => $receivableAccount->id,
                'type' => 'debit',
                'amount' => $amount,
                'description' => "Opening balance - {$this->name}",
            ],
            [
                'account_id' => $equityAccount->id,
                'type' => 'credit',
                'amount' => $amount,
                'description' => "Opening balance - {$this->name}",
            ],
        ], 'customer_opening', $this->id, $this->created_at);
    }

    /**
     * Record a payment received from this customer that isn't tied to any
     * specific Sale - e.g. settling opening_balance or an advance. Posts
     * Dr Cash-or-Bank / Cr Accounts Receivable (1040).
     */
    public function makePayment($amount, $method = 'cash', $date = null, $referenceNo = null, $notes = null, $createdBy = null)
    {
        $payment = null;

        DB::transaction(function () use (&$payment, $amount, $method, $date, $referenceNo, $notes, $createdBy) {
            $payment = $this->payments()->create([
                'payment_date' => $date ?? now(),
                'amount' => $amount,
                'payment_method' => $method,
                'reference_no' => $referenceNo,
                'notes' => $notes,
                'created_by' => $createdBy,
            ]);

            $this->postPaymentJournal($payment, $amount, $method, $date, $referenceNo);
        });

        return $payment;
    }

    /**
     * Change an existing direct payment's amount/method/date/etc. Reverses
     * its old journal entries and reposts fresh ones under the same
     * reference_id, mirroring Expense's update-triggered reverse+repost
     * (Expense.php boot():updated). Does NOT touch any bank-service-charge
     * Expense created alongside the original payment - that's now its own
     * independent record, edited via the Expenses module if needed.
     */
    public function updatePayment(CustomerPayment $payment, $amount, $method = 'cash', $date = null, $referenceNo = null, $notes = null)
    {
        DB::transaction(function () use ($payment, $amount, $method, $date, $referenceNo, $notes) {
            JournalEntry::where('reference_type', 'customer_payment')
                ->where('reference_id', $payment->id)
                ->delete();

            $payment->update([
                'payment_date' => $date ?? now(),
                'amount' => $amount,
                'payment_method' => $method,
                'reference_no' => $referenceNo,
                'notes' => $notes,
            ]);

            $this->postPaymentJournal($payment, $amount, $method, $date, $referenceNo);
        });

        return $payment;
    }

    /**
     * Undo a direct customer payment: removes its journal entries, then the
     * payment row itself.
     */
    public function reversePayment(CustomerPayment $payment)
    {
        DB::transaction(function () use ($payment) {
            JournalEntry::where('reference_type', 'customer_payment')
                ->where('reference_id', $payment->id)
                ->delete();

            $payment->delete();
        });
    }

    private function postPaymentJournal(CustomerPayment $payment, $amount, $method, $date, $referenceNo)
    {
        $receivableAccount = Account::where('code', '1040')->first();
        $debitAccount = $method === 'cash'
            ? Account::where('code', '1010')->first()
            : Account::where('code', '1020')->first();

        if (!$receivableAccount || !$debitAccount) {
            throw new \Exception('Cannot post customer payment: required chart-of-accounts entries (1040/1010/1020) not found.');
        }

        $this->postDoubleEntry([
            [
                'account_id' => $debitAccount->id,
                'type' => 'debit',
                'amount' => $amount,
                'description' => "Payment from Customer: {$this->name} (" . ucfirst(str_replace('_', ' ', $method)) . ")",
            ],
            [
                'account_id' => $receivableAccount->id,
                'type' => 'credit',
                'amount' => $amount,
                'description' => "Payment from Customer: {$this->name}" . ($referenceNo ? " (Ref: {$referenceNo})" : ''),
            ],
        ], 'customer_payment', $payment->id, $date ? \Carbon\Carbon::parse($date) : null);
    }
}
