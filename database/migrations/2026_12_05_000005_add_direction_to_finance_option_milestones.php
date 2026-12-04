<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which way a finance milestone's money goes. `in` (Receivable, every row so
 * far) raises a positive transaction - Expected AR. `out` (Payable) raises a
 * negative one, landing in the payee's payable lane of the Transaction Portal
 * - e.g. Commission 1 / 2 to the Sales Partner, in Commission Payable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_option_milestones', function (Blueprint $table) {
            $table->string('direction', 3)->default('in')->after('payee');
        });
    }

    public function down(): void
    {
        Schema::table('finance_option_milestones', function (Blueprint $table) {
            $table->dropColumn('direction');
        });
    }
};
