<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pre NTP becomes a box like Archived (client request, 2026-12-09): it leaves
 * the board's columns and is opened from its own button above them. Projects
 * wait there from Engineering until the Permit Approval Date moves them to NTP,
 * so the columns hold only the work the funding side can act on.
 *
 * `show_in_list = 0` is the same flag that keeps Archived off the board; Pre
 * NTP stays a valid move destination and keeps its tab on the project page.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('zones')->where('slug', 'pre_ntp')->update(['show_in_list' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('zones')->where('slug', 'pre_ntp')->update(['show_in_list' => true, 'updated_at' => now()]);
    }
};
