<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A finance milestone's transaction is raised by its Trigger (often Project
 * Create) but is only EXPECTED once its Email Trigger happens (e.g. the Permit
 * Approval Date is entered). Until then it is held out of the Transaction
 * Portal's Expected AR (`awaiting_email_trigger`).
 *
 * When the email trigger happens the row keeps the record the client may ask
 * for: when the email went (`email_sent_at`), what triggered it
 * (`email_trigger_label`) and the date that trigger carried
 * (`email_trigger_date`) - which is also its `due_date`.
 *
 * Existing rows stay as they are: none is held, and a milestone transaction
 * whose email already went gets that time from its event. Their trigger date
 * was never recorded, so it is left empty rather than guessed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_transactions', function (Blueprint $table) {
            $table->boolean('awaiting_email_trigger')->default(false)->after('status');
            $table->timestamp('email_sent_at')->nullable()->after('awaiting_email_trigger');
            $table->string('email_trigger_label')->nullable()->after('email_sent_at');
            $table->date('email_trigger_date')->nullable()->after('email_trigger_label');
        });

        Schema::table('project_finance_milestone_events', function (Blueprint $table) {
            $table->date('email_trigger_date')->nullable()->after('email_sent_at');
        });

        DB::table('project_finance_milestone_events')
            ->whereNotNull('account_transaction_id')
            ->whereNotNull('email_sent_at')
            ->orderBy('id')
            ->each(function ($event) {
                DB::table('account_transactions')
                    ->where('id', $event->account_transaction_id)
                    ->whereNull('email_sent_at')
                    ->update(['email_sent_at' => $event->email_sent_at]);
            });

        // An email still waiting for its trigger (raised after 2026_12_05_000003
        // ran): its open transaction is not expected yet either.
        DB::table('project_finance_milestone_events')
            ->whereNotNull('account_transaction_id')
            ->whereNull('email_sent_at')
            ->orderBy('id')
            ->each(function ($event) {
                DB::table('account_transactions')
                    ->where('id', $event->account_transaction_id)
                    ->where('status', 'Open')
                    ->update(['awaiting_email_trigger' => true]);
            });
    }

    public function down(): void
    {
        Schema::table('project_finance_milestone_events', function (Blueprint $table) {
            $table->dropColumn('email_trigger_date');
        });

        Schema::table('account_transactions', function (Blueprint $table) {
            $table->dropColumn(['awaiting_email_trigger', 'email_sent_at', 'email_trigger_label', 'email_trigger_date']);
        });
    }
};
