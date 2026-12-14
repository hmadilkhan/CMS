<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class SubDepartment extends Model
{
    use HasFactory,SoftDeletes;
    protected $guarded = [];

    /**
     * The lanes that used to hold New Construction (ADU) projects, one per
     * department. Retired 2026-12-14: New Construction is now a flag on the
     * project (projects.is_adu), and the lanes are switched off (is_active = 0).
     */
    public const NEW_CONSTRUCTION = 'New Construction';

    protected $casts = [
        'show_in_move_list' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function department(): BelongsTo {
        return $this->belongsTo(Department::class)->withTrashed();
    }

    /**
     * Lanes a user may pick as a move destination. A closed lane is reached and
     * left only by the system, never from a move dropdown.
     */
    public function scopeSelectableForMove($query)
    {
        return $query->where("show_in_move_list", true)->active();
    }

    /**
     * Lanes that are in use: drawn on the board and offered anywhere. A
     * switched-off lane keeps its row only for the history that points at it.
     */
    public function scopeActive($query)
    {
        return $query->where("is_active", true);
    }

    /**
     * The lane a project starts in when it enters a department without a lane
     * being chosen: the first (by order, then id) active lane people can move
     * into. Closed lanes (Install Pending Document, Inspection Pending Fire
     * Review) and the New Construction lanes never qualify.
     */
    public static function firstOpenLane(int $departmentId): ?self
    {
        return static::query()
            ->where("department_id", $departmentId)
            ->selectableForMove()
            ->where("name", "!=", self::NEW_CONSTRUCTION)
            ->orderBy("order")
            ->orderBy("id")
            ->first();
    }

    /** A project sitting in a closed lane cannot be moved by hand. */
    public function isClosedForMovement(): bool
    {
        return ! $this->show_in_move_list;
    }
}
