<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A lane that is switched off ("band", not deleted): it leaves the projects
 * board, the move dropdowns and the starting-lane choice, but the row stays so
 * the task history that points at it (Department Logs) keeps its name.
 *
 * Not the same as show_in_move_list = 0, which is a CLOSED lane: still on the
 * board, filled by the system (follow-up chases), and a project in it can only
 * move backwards.
 *
 * Built to retire the New Construction lanes (client, 2026-12-14). Every lane
 * starts active; `php artisan projects:retire-new-construction-lanes` moves the
 * projects out and switches those lanes off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sub_departments', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('show_in_move_list');
        });
    }

    public function down(): void
    {
        Schema::table('sub_departments', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
