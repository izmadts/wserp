<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\JournalEntry;
use App\Models\Purchase;
use App\Services\PurchaseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Posts the missing Dr Payable (2010) / Cr Cash-Bank entries for purchase
 * payments that were recorded but never reached the ledger.
 *
 * Cause (2fbcf71, 2026-10-18 until the fix): a purchase created directly as
 * "Paid" with cash term was posted with paid_amount still 0, so its own entry
 * credited Payable instead of Cash, but PurchaseController::store() then
 * recorded the payment with posting switched off ("cash was already
 * credited"). Payable stayed inflated and Cash was never reduced
 * (7 live purchases, Rs 23,590).
 *
 * A purchase qualifies when its own entry has a Payable leg and the payment
 * entries debiting Payable add up to less than its payment rows. Its payment
 * entries are then reposted from the payment rows
 * (PurchaseService::repostAllPaymentAccounting), each dated at its own
 * payment date. Stock, the purchase's own entry, paid/due amounts and
 * payment rows are not touched.
 *
 * Runs as a dry run by default; pass --apply to write. One ActivityLog row
 * records every purchase changed with its before/after entries.
 */
class FixPurchasePaymentGaps extends Command
{
    protected $signature = 'ledger:fix-purchase-payment-gaps {--apply : Actually write the changes (default is a dry run)}';

    protected $description = 'Post missing ledger entries for purchase payments (cash "Paid" purchases since Oct 2026)';

    public function handle(PurchaseService $service)
    {
        $apply = (bool) $this->option('apply');
        $payable = Account::where('code', '2010')->first();
        if (!$payable) {
            $this->error('Account 2010 not found.');
            return self::FAILURE;
        }

        $affected = [];
        foreach (Purchase::whereIn('status', ['received', 'partial', 'paid'])->orderBy('id')->get() as $purchase) {
            $hasPayableLeg = JournalEntry::where('reference_type', 'purchase')
                ->where('reference_id', $purchase->id)
                ->where('account_id', $payable->id)
                ->exists();
            if (!$hasPayableLeg) {
                continue; // old-style cash purchase: its own entry credited Cash directly
            }

            $paidRows = round((float) $purchase->payments()->sum('amount'), 2);
            $posted = round((float) JournalEntry::where('reference_type', 'purchase_payment')
                ->where('reference_id', $purchase->id)
                ->where('account_id', $payable->id)
                ->where('type', 'debit')
                ->sum('amount'), 2);

            if ($paidRows - $posted > 0.01) {
                $affected[] = [$purchase, $paidRows, $posted];
            }
        }

        if (!$affected) {
            $this->info('Every purchase payment is already in the ledger.');
            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Invoice', 'Supplier', 'Term', 'Payments', 'In ledger', 'Missing'],
            array_map(fn ($a) => [
                $a[0]->id, $a[0]->invoice_no, $a[0]->supplier?->name, $a[0]->payment_term,
                number_format($a[1], 2), number_format($a[2], 2), number_format($a[1] - $a[2], 2),
            ], $affected)
        );
        $total = array_sum(array_map(fn ($a) => $a[1] - $a[2], $affected));
        $this->line('Total missing: Rs ' . number_format($total, 2) . ' (Payable and Cash/Bank will both go down by this amount).');

        if (!$apply) {
            $this->warn('Dry run - nothing changed. Re-run with --apply to post the missing entries.');
            return self::SUCCESS;
        }

        $snapshot = fn (Purchase $p) => JournalEntry::where('reference_type', 'purchase_payment')
            ->where('reference_id', $p->id)->orderBy('id')
            ->get(['account_id', 'type', 'amount', 'entry_date'])->toArray();

        $log = [];
        DB::transaction(function () use ($affected, $service, $snapshot, &$log) {
            foreach ($affected as [$purchase]) {
                $before = $snapshot($purchase);
                $service->repostAllPaymentAccounting($purchase);
                $log[] = ['purchase_id' => $purchase->id, 'invoice_no' => $purchase->invoice_no, 'before' => $before, 'after' => $snapshot($purchase)];
            }
        });

        ActivityLog::create([
            'user_name' => 'System (artisan)',
            'action' => 'corrected',
            'module' => 'ledger_audit',
            'description' => 'Posted missing purchase payment entries for ' . count($log) . ' purchase(s), Rs ' . number_format($total, 2)
                . ' (Dr Payable 2010 / Cr Cash-Bank). Stock and payment rows untouched.',
            'old_data' => array_map(fn ($l) => ['purchase_id' => $l['purchase_id'], 'entries' => $l['before']], $log),
            'new_data' => array_map(fn ($l) => ['purchase_id' => $l['purchase_id'], 'entries' => $l['after']], $log),
        ]);

        $this->info('Done. Missing payment entries posted.');
        return self::SUCCESS;
    }
}
