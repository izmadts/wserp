<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reverses "phantom" opening stock: an 'opening' entry (Dr Inventory 1030 /
 * Cr Opening Balance Equity 3020, plus its stock_movements row) posted for
 * stock that had ALREADY come in through purchases. The old "Reconcile All
 * Accounts" scanner flagged every product with stock but no opening entry
 * and its fix posted the whole current stock as opening, so the same goods
 * sat in Inventory twice (found in the 29-12-2026 live audit: 9 products,
 * Rs 1,44,174.68, incl. both packaging cartons).
 *
 * An opening is treated as phantom only when BOTH hold:
 *  - it was recorded after the product already had other stock movements
 *    (a real opening is always the first one), and
 *  - the product's other movements alone add up to its current_stock, i.e.
 *    the stock reconciles without it.
 * Anything else is listed as "kept" and left alone.
 *
 * Removing it deletes that product's 'opening' journal entries and the
 * opening stock_movements row. products.current_stock is never touched, so
 * stock does not change - only the double-counted book value goes away.
 *
 * Dry run by default; --apply to change anything. Logged in ActivityLog.
 */
class ReversePhantomOpeningStock extends Command
{
    protected $signature = 'inventory:reverse-phantom-opening {--apply : Actually reverse (default is a dry run)}';

    protected $description = 'Reverse opening-stock ledger entries that double-count stock already bought through purchases';

    public function handle()
    {
        $apply = (bool) $this->option('apply');
        $rows = [];
        $phantoms = [];

        $openings = StockMovement::where('reference_type', 'opening')->orderBy('id')->get();
        foreach ($openings as $opening) {
            $product = Product::find($opening->product_id);
            if (!$product) {
                continue;
            }

            $earlier = StockMovement::where('product_id', $product->id)->where('id', '!=', $opening->id)
                ->where('created_at', '<', $opening->created_at)->count();
            $others = StockMovement::where('product_id', $product->id)->where('id', '!=', $opening->id)->get()
                ->sum(fn ($m) => $m->type === 'in' ? (float) $m->quantity : -(float) $m->quantity);
            $reconcilesWithout = abs($others - (float) $product->current_stock) < 0.01;
            $ledger = (float) JournalEntry::where('reference_type', 'opening')->where('reference_id', $product->id)
                ->where('type', 'debit')->sum('amount');

            $isPhantom = $earlier > 0 && $reconcilesWithout;
            $rows[] = [
                $product->id, mb_substr($product->name, 0, 30), $opening->created_at->format('d-m-Y H:i'),
                rtrim(rtrim(number_format((float) $opening->quantity, 2, '.', ''), '0'), '.'),
                number_format($ledger, 2), $earlier, $reconcilesWithout ? 'yes' : 'no',
                $isPhantom ? 'PHANTOM - reverse' : 'kept (real opening)',
            ];
            if ($isPhantom) {
                $phantoms[] = ['product' => $product, 'movement' => $opening, 'ledger' => $ledger];
            }
        }

        $this->table(['Product', 'Name', 'Opening recorded', 'Qty', 'Ledger Rs', 'Moves before', 'Stock ok without', 'Verdict'], $rows);

        if (!$phantoms) {
            $this->info('No phantom opening stock found. Nothing to do.');
            return self::SUCCESS;
        }

        $total = array_sum(array_column($phantoms, 'ledger'));
        $this->line('');
        $this->line(count($phantoms) . ' phantom opening(s), Rs ' . number_format($total, 2)
            . ' to reverse: Inventory 1030 down, Opening Balance Equity 3020 down by the same. Stock quantities unchanged.');

        if (!$apply) {
            $this->warn('Dry run - nothing changed. Re-run with --apply to reverse.');
            return self::SUCCESS;
        }

        $log = [];
        DB::transaction(function () use ($phantoms, &$log) {
            foreach ($phantoms as $p) {
                $entries = JournalEntry::where('reference_type', 'opening')->where('reference_id', $p['product']->id)->get();
                $log[] = [
                    'product_id' => $p['product']->id,
                    'name' => $p['product']->name,
                    'movement' => $p['movement']->only(['id', 'quantity', 'unit_price', 'total_price', 'created_at']),
                    'entries' => $entries->map->only(['id', 'account_id', 'type', 'amount', 'entry_date'])->all(),
                ];
                JournalEntry::whereIn('id', $entries->pluck('id'))->delete();
                $p['movement']->delete();
            }
        });

        ActivityLog::create([
            'user_name' => 'System (artisan)',
            'action' => 'corrected',
            'module' => 'ledger_audit',
            'description' => 'Reversed ' . count($log) . ' phantom opening stock entr(ies), Rs ' . number_format($total, 2)
                . ' (Inventory 1030 and Opening Balance Equity 3020). current_stock untouched.',
            'old_data' => $log,
            'new_data' => null,
        ]);

        $this->info('Done. Reversed Rs ' . number_format($total, 2) . '. Run "Reconcile All Accounts" afterwards: it should show no issues.');
        return self::SUCCESS;
    }
}
