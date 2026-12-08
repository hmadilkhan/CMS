<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A few words that tell apart projects with the same customer name
 * ("Oak Street", "ADU", "2nd Deal"). The project name is built from it:
 * First-Last - Site Label. See App\Services\ProjectSiteLabelService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('site_label', 60)->nullable()->after('project_name');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('site_label');
        });
    }
};
