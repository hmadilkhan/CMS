<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One funding-side assignment. The latest row for a project is who holds it on
 * the Zones side and the note on its zone card; it never touches the department
 * task. See App\Services\ZoneAssignmentService.
 */
class ProjectZoneAssignment extends Model
{
    protected $guarded = [];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function zone()
    {
        return $this->belongsTo(Zone::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function assigner()
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
