<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A finance milestone's accounting email can wait for its own trigger. The
 * transaction is still raised by the row's trigger (e.g. Project Create); the
 * email goes when `email_trigger` happens (e.g. the Permit Approval Date is
 * entered). Null = with the transaction, as before.
 *
 * `email_sent_at` marks an event whose email went out. Every event that exists
 * already had its email sent when it fired, so they are all marked - none of
 * them is ever mailed again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_option_milestones', function (Blueprint $table) {
            $table->string('email_trigger')->nullable()->after('trigger_milestone_keys');
        });

        Schema::table('project_finance_milestone_events', function (Blueprint $table) {
            $table->timestamp('email_sent_at')->nullable()->after('email_recipients');
        });

        DB::table('project_finance_milestone_events')
            ->whereNull('email_sent_at')
            ->update(['email_sent_at' => DB::raw('COALESCE(triggered_at, created_at)')]);
    }

    public function down(): void
    {
        Schema::table('project_finance_milestone_events', function (Blueprint $table) {
            $table->dropColumn('email_sent_at');
        });

        Schema::table('finance_option_milestones', function (Blueprint $table) {
            $table->dropColumn('email_trigger');
        });
    }
};
