<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The New Construction flag (column name kept from its old label, ADU) moves
 * from the customer to the project, so it marks one job, not a person.
 *
 * Each project takes its customer's value. On 2026-12-14 every live customer
 * had exactly one project, so the copy is one to one. Soft-deleted rows are
 * copied too, so a restored project keeps its flag.
 *
 * customers.is_adu is left in place (still written by the forms, no longer
 * read) so a rollback loses nothing; it can be dropped in a later release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->unsignedTinyInteger('is_adu')->default(0)->after('site_label');
        });

        DB::table('projects')
            ->join('customers', 'customers.id', '=', 'projects.customer_id')
            ->where('customers.is_adu', 1)
            ->update(['projects.is_adu' => 1]);
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('is_adu');
        });
    }
};
