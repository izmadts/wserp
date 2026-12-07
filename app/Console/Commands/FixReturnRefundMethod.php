<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\JournalEntry;
use App\Models\SalesReturn;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-time correction for sales returns that were posted as a cash /
 * bank / cheque refund even though the customer had never paid that money
 * on the invoice. This happened because the return form used to pre-select
 * "Cash". The ledger then shows money leaving Cash/Bank that never left,
 * and the full amount stays stuck in Receivable (1040), although the goods
 * came back. Example on the live data: SR-20261018-RFFR5I, a full return
 * of an unpaid Rs 9,000 credit sale.
 *
 * A return qualifies only when NOTHING of it was refundable, i.e. the
 * sale's paid_amount minus earlier non-credit refunds on the same sale was
 * zero when this return was made. Those returns are switched to 'credit'
 * and only their own 'sales_return' journal entries are reposted (Cr 1040
 * instead of Cr Cash/Bank). Stock, COGS amounts, the sale row and agent
 * commission are not touched. A return that was only PARTLY over the
 * refundable amount is listed for manual review and never changed
 * automatically.
 *
 * Runs as a dry run by default; pass --apply to write the changes. Each
 * applied fix writes an ActivityLog row (module 'ledger_audit') with the
 * journal entries before and after.
 */
class FixReturnRefundMethod extends Command
{
    protected $signature = 'ledger:fix-return-refund-method
        {--apply : Actually write the correction (default is a dry run)}
        {--ids= : Comma-separated sales return IDs to restrict to}';

    protected $description = 'Switch cash/bank refunds on never-paid amounts to credit returns and repost their ledger entries';

    public function handle()
    {
        $query = SalesReturn::with('sale')->where('refund_method', '!=', 'credit')->orderBy('id');
        if ($ids = $this->option('ids')) {
            $query->whereIn('id', array_map('intval', explode(',', $ids)));
        }

        $fix = [];
        $review = [];

        foreach ($query->get() as $return) {
            $sale = $return->sale;
            if (!$sale) {
                continue;
            }

            $earlierRefunds = (float) SalesReturn::where('sale_id', $sale->id)
                ->where('refund_method', '!=', 'credit')
                ->where('id', '<', $return->id)
                ->sum('total_amount');
            $refundable = max(0, round((float) $sale->paid_amount - $earlierRefunds, 2));
            $amount = round((float) $return->total_amount, 2);

            if ($amount <= $refundable + 0.005) {
                continue; // a legitimate refund of money that was really paid
            }

            $row = [$return->id, $return->return_no, $return->refund_method, number_format($amount, 2), $sale->invoice_no, $sale->payment_term, number_format($refundable, 2)];
            if ($refundable <= 0.005) {
                $fix[] = [$return, $row];
            } else {
                $review[] = $row;
            }
        }

        $headers = ['Return ID', 'Return No', 'Refund method', 'Amount', 'Sale', 'Sale term', 'Refundable (paid - earlier refunds)'];

        if (empty($fix) && empty($review)) {
            $this->info('No affected sales returns found.');
            return self::SUCCESS;
        }

        if ($fix) {
            $apply = (bool) $this->option('apply');
            $this->info(($apply ? 'APPLYING' : 'DRY RUN') . ' - ' . count($fix) . " return(s) refunded money that was never paid; will be switched to 'credit':");
            $this->table($headers, array_column($fix, 1));

            if ($apply) {
                foreach ($fix as [$return]) {
                    DB::transaction(function () use ($return) {
                        $entries = fn () => JournalEntry::where('reference_type', 'sales_return')
                            ->where('reference_id', $return->id)
                            ->get(['account_id', 'type', 'amount', 'description'])->toArray();

                        $before = ['refund_method' => $return->refund_method, 'journal_entries' => $entries()];

                        JournalEntry::where('reference_type', 'sales_return')->where('reference_id', $return->id)->delete();
                        $return->refund_method = 'credit';
                        $return->saveQuietly();
                        $return->load('items.saleItem', 'items.product');
                        $return->reverseAccounting();

                        ActivityLog::create([
                            'user_name' => 'system (artisan ledger:fix-return-refund-method)',
                            'action' => 'corrected',
                            'module' => 'ledger_audit',
                            'description' => "Sales Return #{$return->return_no}: refund method '{$before['refund_method']}' -> 'credit' (customer had paid nothing refundable on {$return->sale->invoice_no}); ledger entries reposted, stock untouched.",
                            'old_data' => $before,
                            'new_data' => ['refund_method' => 'credit', 'journal_entries' => $entries()],
                        ]);
                    });
                }
                $this->info('Done. These returns now reduce the customer\'s receivable instead of Cash/Bank.');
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
}
