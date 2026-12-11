<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Show in Zones" on a finance option: do its projects belong on the Funding
 * Manager's Zones board?
 *
 * A Cash deal has no lender, so there is nothing to fund and nothing for the
 * funding side to chase (client request, 2026-12-11). Cash is switched off
 * here - by id 1 or by name, the same way the TPO split migration matched its
 * two - and every other option stays on.
 *
 * The switch only hides and stops new entries. Taking the projects already on
 * the board off it is `php artisan zones:remove-hidden-finance-options`, run by
 * hand once after deploying.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_options', function (Blueprint $table) {
            $table->boolean('show_in_zones')->default(true)->after('dealer_fee_base');
        });

        DB::table('finance_options')
            ->where('id', 1)
            ->orWhereRaw('LOWER(TRIM(name)) = ?', ['cash'])
            ->update(['show_in_zones' => false]);
    }

    public function down(): void
    {
        Schema::table('finance_options', function (Blueprint $table) {
            $table->dropColumn('show_in_zones');
        });
    }
};
