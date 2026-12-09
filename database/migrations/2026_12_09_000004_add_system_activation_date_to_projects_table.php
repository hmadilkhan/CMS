<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Activation department (department 8, the lane after PTO) collects the
 * day the customer's system was switched on. Optional: it does not hold a move.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->date('system_activation_date')->nullable()->after('coc_packet_mailed_out_date');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('system_activation_date');
        });
    }
};
