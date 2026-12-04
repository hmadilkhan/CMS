<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A milestone may fire when OTHER milestones of the same finance option are
 * closed (trigger_type `milestone_closed`): e.g. Commission 1 once Solar
 * Milestone 1 and Battery Milestone 1 are both paid, on whichever closes last.
 * The rows it waits on are stored by `key`, which never changes once a row
 * exists, so editing a watched row never breaks the link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_option_milestones', function (Blueprint $table) {
            $table->json('trigger_milestone_keys')->nullable()->after('trigger_zone_id');
        });
    }

    public function down(): void
    {
        Schema::table('finance_option_milestones', function (Blueprint $table) {
            $table->dropColumn('trigger_milestone_keys');
        });
    }
};
