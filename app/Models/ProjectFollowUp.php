<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProjectFollowUp extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'employee_id',
        'created_by',
        'department_id',
        'sub_department_id',
        'zone_id',
        'follow_up_date',
        'notes',
        'status',
        'resolved_date',
    ];

    protected $casts = [
        'follow_up_date' => 'date',
        'resolved_date' => 'datetime',
    ];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function subDepartment()
    {
        return $this->belongsTo(SubDepartment::class);
    }

    /**
     * Set on a follow-up scheduled from the Zones side. Such a row has no
     * department, so the department-side queries (which all filter on
     * department_id) never see it.
     */
    public function zone()
    {
        return $this->belongsTo(Zone::class);
    }
}
