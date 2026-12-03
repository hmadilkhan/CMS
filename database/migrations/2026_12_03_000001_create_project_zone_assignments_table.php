<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The funding side's own assignment, kept apart from the department task.
 *
 * Assigning a project in Operations closes its task and opens a new one, which
 * changes who Operations sees on the project and the note on its card. The
 * Funding Manager needs to assign a project to themselves or another Funding
 * Manager WITHOUT touching either, so a zone assignment is a row here: the
 * latest row is the current assignee and card note, the older rows are its
 * history - the same shape as tasks, in a table of its own.
 *
 * A follow-up scheduled with it goes in project_follow_ups (so it reaches the
 * assignee's dashboard like any other) with zone_id set and no department, so
 * no department query ever picks it up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_zone_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('zone_id')->nullable();
            $table->unsignedBigInteger('employee_id');
            $table->text('note')->nullable();
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->timestamps();

            $table->index('project_id');
        });

        Schema::table('project_follow_ups', function (Blueprint $table) {
            $table->unsignedBigInteger('zone_id')->nullable()->after('sub_department_id');
            $table->index('zone_id');
        });
    }

    public function down(): void
    {
        Schema::table('project_follow_ups', function (Blueprint $table) {
            $table->dropIndex(['zone_id']);
            $table->dropColumn('zone_id');
        });

        Schema::dropIfExists('project_zone_assignments');
    }
};
