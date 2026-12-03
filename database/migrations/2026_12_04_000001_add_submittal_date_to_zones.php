<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each zone records when its paperwork was submitted ("NTP Submittal Date"),
 * next to the approval date it already keeps in project_zone_dates. Asked for by
 * the client on 2026-12-04 for NTP, M1 and M2. A record only: no finance
 * milestone fires on a submittal date.
 *
 * `zones.has_submittal_date` says which zones collect it, the same way
 * `has_approval_date` does, so a later zone needs a row change and no code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zones', function (Blueprint $table) {
            $table->boolean('has_submittal_date')->default(false)->after('has_approval_date');
        });

        DB::table('zones')->whereIn('slug', ['ntp', 'm1', 'm2'])->update(['has_submittal_date' => true]);

        Schema::table('project_zone_dates', function (Blueprint $table) {
            $table->date('submittal_date')->nullable()->after('approval_date');
        });
    }

    public function down(): void
    {
        Schema::table('project_zone_dates', function (Blueprint $table) {
            $table->dropColumn('submittal_date');
        });

        Schema::table('zones', function (Blueprint $table) {
            $table->dropColumn('has_submittal_date');
        });
    }
};
