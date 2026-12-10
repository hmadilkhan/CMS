<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Installation. */
    private const INSTALLATION_DEPARTMENT_ID = 5;

    private const FIELD = 'monitoring_link';

    /**
     * The Monitoring Link is no longer required to leave Installation (it was
     * for a day, 2026_12_09_000005). The field stays on Installation's form -
     * that is drawn by the Blade, not by this table. It is required instead to
     * move a project from Activation to Archived, which is checked in code
     * (`ProjectController::moveProject()`), not by a row here.
     */
    public function up(): void
    {
        DB::table('project_department_fields')
            ->where('department_id', self::INSTALLATION_DEPARTMENT_ID)
            ->where('field_name', self::FIELD)
            ->delete();
    }

    public function down(): void
    {
        DB::table('project_department_fields')->updateOrInsert(
            ['department_id' => self::INSTALLATION_DEPARTMENT_ID, 'field_name' => self::FIELD],
            ['created_at' => now(), 'updated_at' => now()]
        );
    }
};
