<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Purchase;
use App\Models\Sale;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Re-derives due_amount and status for every received purchase and every
 * posted sale with the single rule now used everywhere
 * (Purchase/Sale::refreshDueAndStatus): due = total - paid - CREDIT returns,
 * and status follows due.
 *
 * Old code left two kinds of stale rows:
 *  - a return that brought due to 0 never updated status, so the invoice
 *    kept showing "Partial" (seen live: PO-261128-00028);
 *  - a payment made after a return recomputed due as total - paid,
 *    adding the returned amount back.
 *
 * Only due_amount and status change. Journal entries, stock, payments and
 * commission are not touched, and no events fire (saveQuietly). Run
 * ledger:fix-return-refund-method FIRST, because it decides which returns
 * count as credit.
 *
 * Runs as a dry run by default; pass --apply to write the changes. One
 * ActivityLog row summarises everything that changed.
 */
class RecalcDueAndStatus extends Command
{
    protected $signature = 'ledger:recalc-due-status {--apply : Actually write the changes (default is a dry run)}';

    protected $description = 'Recalculate due_amount/status of purchases and sales (credit returns only reduce due)';

    public function handle()
    {
        $apply = (bool) $this->option('apply');
        $changes = [];

        $sets = [
            'purchase' => Purchase::whereIn('status', ['received', 'partial', 'paid'])->orderBy('id')->get(),
            'sale' => Sale::whereIn('status', ['confirmed', 'partial', 'paid'])->orderBy('id')->get(),
        ];

        foreach ($sets as $type => $rows) {
            foreach ($rows as $model) {
                $oldDue = round((float) $model->due_amount, 2);
                $oldStatus = $model->status;
                $model->refreshDueAndStatus();

                if (abs($oldDue - (float) $model->due_amount) > 0.01 || $oldStatus !== $model->status) {
                    $changes[] = [$type, $model, [
                        $type, $model->id, $model->invoice_no,
                        number_format((float) $model->total_amount, 2), number_format((float) $model->paid_amount, 2),
                        number_format($oldDue, 2) . ' -> ' . number_format((float) $model->due_amount, 2),
                        $oldStatus . ($oldStatus !== $model->status ? ' -> ' . $model->status : ''),
                    ]];
                }
            }
        }

        if (!$changes) {
            $this->info('Every purchase and sale already has the correct due amount and status.');
            return self::SUCCESS;
        }

        $this->info(($apply ? 'APPLYING' : 'DRY RUN') . ' - ' . count($changes) . ' invoice(s) would change:');
        $this->table(['Type', 'ID', 'Invoice', 'Total', 'Paid', 'Due (old -> new)', 'Status'], array_column($changes, 2));

        if (!$apply) {
            $this->warn('Nothing was written. Re-run with --apply to commit.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($changes) {
            foreach ($changes as [, $model]) {
                $model->saveQuietly();
            }

            ActivityLog::create([
                'user_name' => 'system (artisan ledger:recalc-due-status)',
                'action' => 'corrected',
                'module' => 'ledger_audit',
                'description' => 'Recalculated due/status of ' . count($changes) . ' invoice(s): due = total - paid - credit returns. Ledger untouched.',
                'new_data' => array_map(fn ($c) => array_combine(['type', 'id', 'invoice', 'total', 'paid', 'due', 'status'], $c[2]), $changes),
            ]);
        });

        $this->info('Done.');
        return self::SUCCESS;
    }
}
