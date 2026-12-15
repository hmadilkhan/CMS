<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The PTO department's MSA request, and the Pre-Inspection lane built on it.
 *
 * msa_request_date / msa_request_number are two PTO department fields. The
 * Pre-Inspection lane shows a project from the moment its Solar Install Date is
 * entered until BOTH of them are filled (client, 2026-12-15).
 *
 * pre_inspection_lane_at marks the projects that lane is for: it is stamped the
 * first time the Solar Install Date is entered, from this release on. Projects
 * whose install date was filed before it stay off the lane (client: new projects
 * only), so it is deliberately not backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->date('msa_request_date')->nullable()->after('pto_approval_date');
            $table->string('msa_request_number')->nullable()->after('msa_request_date');
            $table->timestamp('pre_inspection_lane_at')->nullable()->after('msa_request_number');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['msa_request_date', 'msa_request_number', 'pre_inspection_lane_at']);
        });
    }
};
