<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectFollowUp;
use App\Models\ProjectZoneAssignment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The funding side's own assignment of a project - see docs/zones.md §6.
 *
 * A Funding Manager assigns a project to themselves or another Funding Manager,
 * with a card note and optionally a follow-up. None of it touches the department
 * task: Operations' assignee and its card note stay exactly as they were.
 */
class ZoneAssignmentService
{
    /**
     * The people a zone assignment can go to: every Funding Manager with an
     * employee record. The employee record is what a follow-up (and the
     * dashboard that lists it) is keyed on, the same rule the @mention list uses.
     *
     * @return Collection<int, Employee>
     */
    public function candidates(): Collection
    {
        $role = config('zones.role', 'Funding Manager');

        return Employee::query()
            ->select('id', 'name', 'user_id')
            // Employee::user() includes deleted users; a deleted login is no one to assign to.
            ->whereHas('user', fn ($user) => $user->whereNull('users.deleted_at')
                ->whereHas('roles', fn ($query) => $query->where('name', $role)))
            ->orderBy('name')
            ->get();
    }

    public function isCandidate(int $employeeId): bool
    {
        return $this->candidates()->contains('id', $employeeId);
    }

    /**
     * Record the assignment and, when a date is given, the follow-up.
     *
     * The follow-up carries $followUpNote when given, else the card note.
     * Scheduling a follow-up resolves the project's previous pending zone
     * follow-up, as Operations does for its own: one open funding reminder per
     * project, not a pile of them.
     */
    public function assign(Project $project, int $employeeId, ?string $note, ?string $followUpDate, ?User $by, ?string $followUpNote = null): ProjectZoneAssignment
    {
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;
        $followUpNote = $followUpNote !== null && trim($followUpNote) !== '' ? trim($followUpNote) : null;

        return DB::transaction(function () use ($project, $employeeId, $note, $followUpDate, $by, $followUpNote) {
            $previous = $project->zoneAssignment()->with('employee:id,name')->first();

            $assignment = ProjectZoneAssignment::create([
                'project_id' => $project->id,
                'zone_id' => $project->zone_id,
                'employee_id' => $employeeId,
                'note' => $note,
                'assigned_by' => $by?->id,
            ]);

            if ($followUpDate) {
                ProjectFollowUp::where('project_id', $project->id)
                    ->whereNotNull('zone_id')
                    ->where('status', 'Pending')
                    ->update(['status' => 'Resolved', 'resolved_date' => now()]);

                ProjectFollowUp::create([
                    'project_id' => $project->id,
                    'employee_id' => $employeeId,
                    'created_by' => $by?->id,
                    'zone_id' => $project->zone_id,
                    'follow_up_date' => $followUpDate,
                    // Its own note when one was given (the board's popup), else the card note.
                    'notes' => $followUpNote ?? $note ?? 'Zone follow-up scheduled',
                    'status' => 'Pending',
                ]);
            }

            $assignee = Employee::withTrashed()->find($employeeId)?->name ?? 'an employee';
            $actor = $by?->name ?? 'A user';
            $message = $previous && (int) $previous->employee_id === $employeeId
                ? "{$actor} updated the zone card note"
                : "{$actor} assigned the project to {$assignee} on the Zones side";

            activity('project')
                ->performedOn($project)
                ->causedBy($by)
                ->setEvent('updated')
                ->withProperties(array_filter([
                    'zone_assignee' => $assignee,
                    'zone_card_note' => $note,
                    'follow_up_date' => $followUpDate,
                ]))
                ->log($message.($followUpDate ? ", follow-up on {$followUpDate}." : '.'));

            return $assignment;
        });
    }
}
