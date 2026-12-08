<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\JournalEntry;
use App\Models\PurchasePayment;
use App\Models\PurchaseReturn;
use App\Models\SalePayment;
use App\Models\SalesReturn;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-time correction for SALES and PURCHASE returns that were posted as a
 * cash / bank / cheque refund even though no money had been paid on that
 * invoice when the return was made. This happened because both return forms
 * used to pre-select "Cash". The ledger then shows money moving through
 * Cash/Bank that never moved, and the full amount stays stuck in
 * Receivable (1040) or Payable (2010), although the goods were returned.
 * Seen on the live data:
 *   SR-20261018-RFFR5I  Rs 9,000 cash refund on an unpaid credit sale
 *   PR-20261008-0HVRIC  Rs 27,000 cash refund on an unpaid purchase
 *
 * "Refundable" is worked out AS OF THE RETURN: payments recorded on that
 * invoice up to the moment the return was created, minus earlier non-credit
 * refunds on the same invoice. Payments made later don't count, because
 * there was nothing to refund when the return happened.
 *
 * A return is fixed automatically only when NOTHING was refundable. It is
 * switched to 'credit', its own journal entries are reposted (against
 * 1040/2010 instead of Cash/Bank), and the parent invoice's due/status is
 * refreshed. Stock, COGS amounts and agent commission are untouched. A
 * return that was only PARTLY over the refundable amount is listed for
 * manual review and never changed.
 *
 * Runs as a dry run by default; pass --apply to write the changes. Each
 * fix writes an ActivityLog row (module 'ledger_audit') with the before
 * and after state.
 */
class FixReturnRefundMethod extends Command
{
    protected $signature = 'ledger:fix-return-refund-method
        {--apply : Actually write the correction (default is a dry run)}
        {--ids= : Comma-separated SALES return IDs to restrict to}
        {--purchase-ids= : Comma-separated PURCHASE return IDs to restrict to}';

    protected $description = 'Switch sales/purchase returns refunded in cash/bank on never-paid amounts to credit, and repost their ledger entries';

    public function handle()
    {
        $apply = (bool) $this->option('apply');
        $headers = ['Type', 'Return ID', 'Return No', 'Refund method', 'Amount', 'Invoice', 'Refundable when returned'];
        $fix = [];
        $review = [];

        // ---- Sales returns ------------------------------------------------
        $salesQuery = SalesReturn::with('sale')->where('refund_method', '!=', 'credit')->orderBy('id');
        if ($ids = $this->option('ids')) {
            $salesQuery->whereIn('id', array_map('intval', explode(',', $ids)));
        } elseif ($this->option('purchase-ids')) {
            $salesQuery->whereRaw('1 = 0');
        }
        foreach ($salesQuery->get() as $return) {
            if (!$return->sale) {
                continue;
            }
            $paidThen = (float) SalePayment::where('sale_id', $return->sale_id)->where('status', 'approved')
                ->where('created_at', '<=', $return->created_at)->sum('amount');
            $earlier = (float) SalesReturn::where('sale_id', $return->sale_id)->where('refund_method', '!=', 'credit')
                ->where('id', '<', $return->id)->sum('total_amount');
            $this->classify('sale', $return, $return->sale->invoice_no, max(0, round($paidThen - $earlier, 2)), $fix, $review);
        }

        // ---- Purchase returns ---------------------------------------------
        $purchaseQuery = PurchaseReturn::with('purchase')->where('refund_method', '!=', 'credit')->orderBy('id');
        if ($pids = $this->option('purchase-ids')) {
            $purchaseQuery->whereIn('id', array_map('intval', explode(',', $pids)));
        } elseif ($this->option('ids')) {
            $purchaseQuery->whereRaw('1 = 0');
        }
        foreach ($purchaseQuery->get() as $return) {
            if (!$return->purchase) {
                continue;
            }
            $paidThen = (float) PurchasePayment::where('purchase_id', $return->purchase_id)
                ->where('created_at', '<=', $return->created_at)->sum('amount');
            $earlier = (float) PurchaseReturn::where('purchase_id', $return->purchase_id)->where('refund_method', '!=', 'credit')
                ->where('id', '<', $return->id)->sum('total_amount');
            $this->classify('purchase', $return, $return->purchase->invoice_no, max(0, round($paidThen - $earlier, 2)), $fix, $review);
        }

        if (empty($fix) && empty($review)) {
            $this->info('No affected returns found.');
            return self::SUCCESS;
        }

        if ($fix) {
            $this->info(($apply ? 'APPLYING' : 'DRY RUN') . ' - ' . count($fix) . " return(s) refunded money that was never paid; will be switched to 'credit':");
            $this->table($headers, array_column($fix, 2));

            if ($apply) {
                foreach ($fix as [$type, $return]) {
                    $type === 'sale' ? $this->fixSalesReturn($return) : $this->fixPurchaseReturn($return);
                }
                $this->info('Done. These returns now reduce the receivable/payable instead of Cash/Bank.');
            } else {
                $this->warn('Nothing was written. Re-run with --apply to commit.');
            }
        }

        if ($review) {
            $this->warn(count($review) . ' return(s) refunded MORE than was paid but not all of it - NOT changed, review manually:');
            $this->table($headers, $review);
        }

        return self::SUCCESS;
    }

    private function classify(string $type, $return, string $invoice, float $refundable, array &$fix, array &$review): void
    {
        $amount = round((float) $return->total_amount, 2);
        if ($amount <= $refundable + 0.005) {
            return; // a legitimate refund of money that was really paid
        }

        $row = [$type, $return->id, $return->return_no, $return->refund_method, number_format($amount, 2), $invoice, number_format($refundable, 2)];
        if ($refundable <= 0.005) {
            $fix[] = [$type, $return, $row];
        } else {
            $review[] = $row;
        }
    }

    private function fixSalesReturn(SalesReturn $return): void
    {
        DB::transaction(function () use ($return) {
            $before = $this->snapshot('sales_return', $return, $return->sale);

            JournalEntry::where('reference_type', 'sales_return')->where('reference_id', $return->id)->delete();
            $return->refund_method = 'credit';
            $return->saveQuietly();
            $return->load('items.saleItem', 'items.product');
            $return->reverseAccounting();

            $sale = $return->sale->fresh();
            $sale->refreshDueAndStatus();
            $sale->saveQuietly();

            $this->log("Sales Return #{$return->return_no}", $before, $this->snapshot('sales_return', $return, $sale));
        });
    }

    private function fixPurchaseReturn(PurchaseReturn $return): void
    {
        DB::transaction(function () use ($return) {
            $before = $this->snapshot('purchase_return', $return, $return->purchase);

            JournalEntry::where('reference_type', 'purchase_return')->where('reference_id', $return->id)->delete();
            $return->refund_method = 'credit';
            $return->saveQuietly();
            $return->postReturnAccounting();

            $purchase = $return->purchase->fresh();
            $purchase->refreshDueAndStatus();
            $purchase->saveQuietly();

            $this->log("Purchase Return #{$return->return_no}", $before, $this->snapshot('purchase_return', $return, $purchase));
        });
    }

    private function snapshot(string $refType, $return, $invoice): array
    {
        return [
            'refund_method' => $return->refund_method,
            'invoice' => $invoice->only(['invoice_no', 'status', 'paid_amount', 'due_amount']),
            'journal_entries' => JournalEntry::where('reference_type', $refType)->where('reference_id', $return->id)
                ->get(['account_id', 'type', 'amount', 'description'])->toArray(),
        ];
    }

    private function log(string $what, array $before, array $after): void
    {
        ActivityLog::create([
            'user_name' => 'system (artisan ledger:fix-return-refund-method)',
            'action' => 'corrected',
            'module' => 'ledger_audit',
            'description' => "{$what}: refund method '{$before['refund_method']}' -> 'credit' (nothing had been paid on {$before['invoice']['invoice_no']} when it was returned); ledger entries reposted, stock untouched.",
            'old_data' => $before,
            'new_data' => $after,
        ]);
    }
}
