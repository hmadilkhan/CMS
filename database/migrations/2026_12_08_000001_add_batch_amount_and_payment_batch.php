<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part of a payable in a batch, and which batch each payment went out in.
 *
 *   pay_run_amount (account_transactions, project_invoice_details)
 *       How much of the balance the batch on `pay_run_date` is to pay.
 *       Null = the whole balance (every batch made before this).
 *
 *   transaction_payments.pay_run_date
 *       The batch a payment was made in. Kept on the payment, so a payable
 *       paid across two batches still shows under both. Null = paid outside
 *       a batch (and every payment made before this).
 *
 * Nothing is backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_transactions', function (Blueprint $table) {
            $table->decimal('pay_run_amount', 18, 2)->nullable()->after('pay_run_date');
        });

        Schema::table('project_invoice_details', function (Blueprint $table) {
            $table->decimal('pay_run_amount', 18, 2)->nullable()->after('pay_run_date');
        });

        Schema::table('transaction_payments', function (Blueprint $table) {
            $table->date('pay_run_date')->nullable()->after('paid_on');
            $table->index('pay_run_date');
        });
    }

    public function down(): void
    {
        Schema::table('transaction_payments', function (Blueprint $table) {
            $table->dropIndex(['pay_run_date']);
            $table->dropColumn('pay_run_date');
        });

        Schema::table('project_invoice_details', function (Blueprint $table) {
            $table->dropColumn('pay_run_amount');
        });

        Schema::table('account_transactions', function (Blueprint $table) {
            $table->dropColumn('pay_run_amount');
        });
    }
};
