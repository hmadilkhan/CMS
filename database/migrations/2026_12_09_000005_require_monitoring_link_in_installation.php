<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Installation. */
    private const INSTALLATION_DEPARTMENT_ID = 5;

    private const FIELD = 'monitoring_link';

    /**
     * The Monitoring Link becomes required to leave Installation.
     *
     * `ProjectController::moveProject()` builds its required-field check from
     * `project_department_fields`, so this row is the whole change: moving a
     * project forward out of Installation (to Inspection) is refused, naming
     * "Monitoring Link", until the field is filled in. Saving the Installation
     * fields with it empty still works. Projects already in Installation are
     * not touched - an empty link only stops their next move forward.
     */
    public function up(): void
    {
        DB::table('project_department_fields')->updateOrInsert(
            ['department_id' => self::INSTALLATION_DEPARTMENT_ID, 'field_name' => self::FIELD],
            ['created_at' => now(), 'updated_at' => now()]
        );
    }

    public function down(): void
    {
        DB::table('project_department_fields')
            ->where('department_id', self::INSTALLATION_DEPARTMENT_ID)
            ->where('field_name', self::FIELD)
            ->delete();
    }
};
