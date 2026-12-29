<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\Expense;
use App\Models\Income;
use App\Models\JournalEntry;
use App\Models\MoneyTransfer;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off correction from the 29-12-2026 accounting audit, part A: money
 * that is not business income or expense was entered on the Incomes /
 * Expenses screens, so it went through Other Income (4020) and General
 * Expenses (5030) and distorted profit:
 *
 *  - loans from Store.izmafood.com and their repayments   -> 2040 Loan - Store
 *  - Sidra Basharat's investment                         -> 3030 Investor Capital
 *  - her monthly profit-share payments                     -> 3031 Profit Share Paid
 *  - the owner's (Mubashar's) personal spending           -> 3011 Owner's Drawings
 *  - money the owner put in                               -> 3010 Owner's Capital
 *  - Sallaamti charity money received and paid out        -> 2050 Charity Fund
 *  - an old sale from before the system started           -> 3020 Opening Balance Equity
 *
 * Each listed row is turned into a Money Transfer with the SAME date,
 * amount and cash/bank account (so Cash and Bank never change, on any
 * day), and the original Income/Expense is soft-deleted, which reverses its
 * own ledger entries. A row is only touched if it still exists with the
 * expected amount and a matching title; anything else is skipped and
 * reported. Re-running is safe: a row already converted (its RECLASS-...
 * transfer exists) is skipped.
 *
 * Dry run by default; --apply to change anything. Logged in ActivityLog.
 */
class ReclassifyOwnerLoanEntries extends Command
{
    protected $signature = 'ledger:reclassify-owner-loans {--apply : Actually convert the rows (default is a dry run)}';

    protected $description = 'Move loans, investor money, owner drawings and charity money out of Income/Expenses into the right accounts';

    /** code => [name, type, normal_balance] for accounts this needs. */
    private const ACCOUNTS = [
        '2040' => ['Loan - Store.izmafood.com', 'Liability', 'Credit'],
        '2050' => ['Charity Fund - Sallaamti', 'Liability', 'Credit'],
        '3030' => ['Investor Capital - Sidra Basharat', 'Equity', 'Credit'],
        // Her monthly payments are advances on her yearly profit share (10% of
        // profit), kept apart so her capital stays at what she put in and the
        // year-end share can be settled against what was already paid.
        '3031' => ['Investor Profit Share Paid - Sidra Basharat', 'Equity', 'Debit'],
    ];

    /**
     * [Income|Expense, id, amount, title must contain, target account code, what it really is]
     */
    private function plan(): array
    {
        $rows = [];
        foreach ([1, 4, 6, 8, 11, 12, 13, 14, 16, 17] as $id) {
            $rows[] = ['income', $id, null, 'store', '2040', 'Loan received from Store'];
        }
        $rows[] = ['income', 7, 300000, 'invest', '3030', 'Investment by Sidra Basharat'];
        $rows[] = ['income', 5, 9000, 'mubashar', '3010', 'Owner put money in'];
        $rows[] = ['income', 15, 5700, 'sallaamti', '2050', 'Charity money received (Sallaamti)'];
        $rows[] = ['income', 2, 8500, 'old sale', '3020', 'Old sale from before the system started'];

        foreach ([9, 60, 67, 88, 129, 137, 147, 168, 204] as $id) {
            $rows[] = ['expense', $id, null, 'store', '2040', 'Store loan repaid / paid on Store\'s behalf'];
        }
        // Paid to Waseem (Store.izmafood.com) - confirmed by the owner as Store.
        foreach ([42, 100, 104] as $id) {
            $rows[] = ['expense', $id, 1000, 'waseem', '2040', 'Paid to Waseem for Store (loan repaid)'];
        }
        foreach ([4, 16, 25, 47, 61, 119, 138, 171, 178, 182, 183, 193, 199] as $id) {
            $rows[] = ['expense', $id, null, 'mubashar', '3011', 'Owner\'s personal spending (drawings)'];
        }
        $rows[] = ['expense', 201, 2800, 'home', '3011', 'Owner\'s home bill (drawings)'];
        $rows[] = ['expense', 91, 3500, 'sidra', '3031', 'Monthly profit share paid to investor Sidra'];
        $rows[] = ['expense', 176, 4000, 'sidra', '3031', 'Monthly profit share paid to investor Sidra'];
        $rows[] = ['expense', 179, 3000, 'sallaamti', '2050', 'Charity money paid out (Sallaamti)'];
        $rows[] = ['expense', 181, 1700, 'sallaamti', '2050', 'Charity money paid out (Sallaamti)'];

        return $rows;
    }

    public function handle()
    {
        $apply = (bool) $this->option('apply');

        // ---- Accounts ---------------------------------------------------
        $accountNotes = [];
        foreach (self::ACCOUNTS as $code => [$name, $type, $normal]) {
            if (Account::where('code', $code)->exists()) {
                continue;
            }
            // The unused "STORE.izmafood.com" account (code 4021, filed under
            // Other Income) becomes the Store loan account instead of a
            // second one being created next to it.
            $old = $code === '2040' ? Account::where('code', '4021')->where('type', 'Liability')->first() : null;
            if ($old && !JournalEntry::where('account_id', $old->id)->exists()) {
                $accountNotes[] = "Rename unused account 4021 \"{$old->name}\" to {$code} \"{$name}\" (no parent)";
            } else {
                $accountNotes[] = "Create account {$code} \"{$name}\" ({$type})";
            }
        }

        // ---- Rows -------------------------------------------------------
        $table = [];
        $todo = [];
        $sum = ['income' => 0.0, 'expense' => 0.0];
        $byTarget = [];
        foreach ($this->plan() as [$kind, $id, $amount, $needle, $target, $label]) {
            $ref = 'RECLASS-' . ($kind === 'income' ? 'INC' : 'EXP') . '-' . $id;
            $row = $kind === 'income' ? Income::withTrashed()->find($id) : Expense::withTrashed()->find($id);
            $title = $row->title ?? '-';
            $status = match (true) {
                MoneyTransfer::where('reference_no', $ref)->exists() => 'already done',
                !$row => 'SKIP: not found',
                $row->trashed() => 'SKIP: deleted',
                $amount !== null && abs((float) $row->amount - $amount) > 0.001 => 'SKIP: amount changed',
                stripos($title, $needle) === false => 'SKIP: title does not match',
                $kind === 'expense' && $row->status !== 'paid' => 'SKIP: not a paid expense',
                default => 'convert',
            };
            $date = $row ? ($kind === 'income' ? $row->income_date : $row->expense_date) : null;
            $table[] = [
                ucfirst($kind) . ' #' . $id, $date ? \Carbon\Carbon::parse($date)->format('d-m-Y') : '-',
                mb_substr($title, 0, 34), $row ? number_format((float) $row->amount, 2) : '-',
                $row ? ($row->payment_method === 'cash' ? 'Cash' : 'Bank') : '-', $target . ' ' . $label, $status,
            ];
            if ($status === 'convert') {
                $todo[] = compact('kind', 'row', 'target', 'label', 'ref', 'date');
                $sum[$kind] += (float) $row->amount;
                $byTarget[$target] = ($byTarget[$target] ?? 0) + ($kind === 'income' ? 1 : -1) * (float) $row->amount;
            }
        }

        $this->table(['Entry', 'Date', 'Title', 'Amount', 'Paid via', 'Moves to', 'Status'], $table);
        foreach ($accountNotes as $n) {
            $this->line('Account: ' . $n);
        }

        if (!$todo) {
            $this->info('Nothing to convert.');
            return self::SUCCESS;
        }

        $this->line('');
        $this->line(count($todo) . ' entries to convert. Cash and Bank stay exactly the same on every date.');
        $this->line('Other Income goes down by Rs ' . number_format($sum['income'], 2)
            . '; Expenses go down by Rs ' . number_format($sum['expense'], 2) . '.');
        foreach ($byTarget as $code => $net) {
            $this->line("  {$code} " . (self::ACCOUNTS[$code][0] ?? Account::where('code', $code)->value('name'))
                . ': ' . ($net >= 0 ? 'credit' : 'debit') . ' Rs ' . number_format(abs($net), 2));
        }

        if (!$apply) {
            $this->warn('Dry run - nothing changed. Re-run with --apply to convert.');
            return self::SUCCESS;
        }

        $adminId = User::where('role', 'admin')->orderBy('id')->value('id');
        $log = [];
        DB::transaction(function () use ($todo, $adminId, &$log) {
            $accounts = $this->ensureAccounts();
            $cash = Account::where('code', '1010')->firstOrFail();
            $bank = Account::where('code', '1020')->firstOrFail();

            foreach ($todo as $t) {
                $row = $t['row'];
                $money = $row->payment_method === 'cash' ? $cash : $bank;
                $target = $accounts[$t['target']] ?? Account::where('code', $t['target'])->firstOrFail();
                [$from, $to] = $t['kind'] === 'income' ? [$target, $money] : [$money, $target];

                $before = JournalEntry::where('reference_type', $t['kind'])->where('reference_id', $row->id)
                    ->get(['id', 'account_id', 'type', 'amount', 'entry_date'])->toArray();
                $row->delete(); // soft delete; its deleting hook reverses its ledger entries

                $transfer = MoneyTransfer::create([
                    'from_account_id' => $from->id,
                    'to_account_id' => $to->id,
                    'amount' => $row->amount,
                    'transfer_date' => \Carbon\Carbon::parse($t['date'])->toDateString(),
                    'status' => 'completed',
                    'description' => mb_substr("Reclassified from " . ucfirst($t['kind']) . " #{$row->id} ({$row->title}): {$t['label']}", 0, 250),
                    'reference_no' => $t['ref'],
                    'created_by' => $adminId,
                ]);

                $log[] = [
                    'from' => ucfirst($t['kind']) . ' #' . $row->id, 'title' => $row->title, 'amount' => (float) $row->amount,
                    'old_entries' => $before, 'money_transfer_id' => $transfer->id, 'to_account' => $t['target'],
                ];
            }
        });

        ActivityLog::create([
            'user_name' => 'System (artisan)',
            'action' => 'corrected',
            'module' => 'ledger_audit',
            'description' => 'Reclassified ' . count($log) . ' Income/Expense entries (loans, investor money, owner drawings, charity) into Money Transfers. Cash/Bank unchanged.',
            'old_data' => $log,
            'new_data' => null,
        ]);

        $this->info('Done. ' . count($log) . ' entries converted. Run "Reconcile All Accounts" and check the Trial Balance.');
        return self::SUCCESS;
    }

    /** Creates (or renames 4021 into) the accounts this needs; returns code => Account. */
    private function ensureAccounts(): array
    {
        $out = [];
        foreach (self::ACCOUNTS as $code => [$name, $type, $normal]) {
            $account = Account::where('code', $code)->first();
            if (!$account && $code === '2040') {
                $old = Account::where('code', '4021')->where('type', 'Liability')->first();
                if ($old && !JournalEntry::where('account_id', $old->id)->exists()) {
                    $old->update(['code' => $code, 'name' => $name, 'parent_id' => null, 'is_active' => true]);
                    $account = $old;
                }
            }
            $out[$code] = $account ?? Account::create([
                'code' => $code, 'name' => $name, 'type' => $type, 'normal_balance' => $normal, 'is_active' => true,
            ]);
        }
        return $out;
    }
}
