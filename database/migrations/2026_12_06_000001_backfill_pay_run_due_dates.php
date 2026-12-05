<?php

use App\Models\AccountTransaction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Open commission (Sales Partner) and labor (Sub-Contractor) payables are due
 * on the pay run: the Friday of the week after their date. The Labor Payable
 * never had a due date, and a commission raised by a finance milestone with
 * "No email" never got one, so the portal showed "Due -" and never "overdue".
 * New rows get it from AccountTransaction::booted(); this fills the open ones
 * already there. Paid rows are left alone (they sit in the week paid), and a
 * due date already set is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('account_transactions')
            ->whereIn('payee', AccountTransaction::PAY_RUN_PAYEES)
            ->where('amount', '<', 0)
            ->where('status', 'Open')
            ->whereNull('due_date')
            ->whereNotNull('transaction_date')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->each(function ($row) {
                DB::table('account_transactions')->where('id', $row->id)->update([
                    'due_date' => AccountTransaction::payRunDueDate($row->transaction_date)->toDateString(),
                ]);
            });
    }

    public function down(): void
    {
        // The rows filled here cannot be told from ones given a date by hand.
    }
};
