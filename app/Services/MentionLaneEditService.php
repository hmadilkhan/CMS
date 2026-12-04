<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDepartment;
use App\Models\NotesMention;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * An @mention lends the mentioned employee their OWN department's lane on the
 * project - its Notes and Files, nothing else - without the project moving
 * there. Example: the project is in Installation, an Engineering manager is
 * mentioned, and from the email link they can add Engineering notes and files.
 *
 * - The lane is the user's own department(s) from employee_departments, not the
 *   lane the note was written in (that is always the project's current lane,
 *   which is editable anyway).
 * - The access opens only when the user opens the mention's link (email or bell
 *   - both carry it) and ends at notes_mentions.edit_expires_at, set to
 *   editDays() after the mention (config/mentions.php, MENTION_EDIT_DAYS).
 * - The link is signed (cannot be altered or pointed at another mention) but
 *   carries NO expiry of its own: edit_expires_at is the only clock, so an
 *   already-sent link can be ended early or extended (`mentions:expiry`).
 * - A later mention starts a fresh window.
 */
class MentionLaneEditService
{
    public const DEFAULT_EDIT_DAYS = 7;

    /** @var array<string, array<int, Carbon>> "user:project" => [department_id => expires_at] */
    private array $grants = [];

    /** How long a new mention's access lasts (MENTION_EDIT_DAYS, at least 1). */
    public function editDays(): int
    {
        return max(1, (int) config('mentions.edit_days', self::DEFAULT_EDIT_DAYS));
    }

    public function expiresAtFrom(?Carbon $from = null): Carbon
    {
        return ($from ?? now())->copy()->addDays($this->editDays());
    }

    /**
     * The link put in the mention's email and bell entry. Signed relative to
     * the path, so a different host or scheme in front of the app (proxy,
     * http vs https) does not break the signature. No expiry in the link -
     * see the class note.
     */
    public function linkFor(NotesMention $mention): string
    {
        return url(URL::signedRoute('projects.mention-link', ['mention' => $mention->id], null, false));
    }

    public function isActive(NotesMention $mention): bool
    {
        return $mention->edit_expires_at !== null && $mention->edit_expires_at->isFuture();
    }

    /** Called when the mentioned user opens the link: the first open starts the access. */
    public function open(NotesMention $mention): void
    {
        if ($mention->edit_link_opened_at === null) {
            $mention->forceFill(['edit_link_opened_at' => now()])->save();
        }

        $this->grants = [];
    }

    /** @return array<int, int> */
    public function userDepartmentIds(User $user): array
    {
        $employeeIds = Employee::where('user_id', $user->id)->pluck('id');

        if ($employeeIds->isEmpty()) {
            return [];
        }

        return EmployeeDepartment::whereIn('employee_id', $employeeIds)
            ->pluck('department_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** The user's departments, in pipeline order (Department's global scope). */
    public function userDepartments(User $user)
    {
        return Department::whereIn('id', $this->userDepartmentIds($user))->get(['id', 'name', 'sort_order']);
    }

    /**
     * The notice the project page shows when it was opened from a mention link
     * (?mention=<id>): what the user may edit and until when, or that the link
     * has expired. Null unless the mention is this user's, on this project.
     *
     * @return array{type: string, message: string}|null
     */
    public function noticeFor($mentionId, ?User $user, int $projectId): ?array
    {
        if (! $mentionId || ! $user) {
            return null;
        }

        $mention = NotesMention::where('id', (int) $mentionId)
            ->where('user_id', $user->id)
            ->where('project_id', $projectId)
            ->first();

        if (! $mention || $mention->edit_expires_at === null) {
            return null;
        }

        $until = $mention->edit_expires_at->format('M j, Y g:i A');

        if (! $this->isActive($mention)) {
            return [
                'type' => 'warning',
                'message' => "This mention link expired on {$until}. You can still view the project, but its notes and files are read-only for you. Ask to be mentioned again if you still need to add to them.",
            ];
        }

        $departments = $this->userDepartments($user);

        if ($departments->isEmpty()) {
            return null;
        }

        return [
            'type' => 'info',
            'message' => 'You were mentioned on this project. You can add notes and upload files in '
                . $departments->pluck('name')->implode(', ')
                . " until {$until}, without the project moving there.",
        ];
    }

    /**
     * Lanes this user may add notes and files to on this project through a
     * mention link they have opened, with when that ends.
     *
     * Memoised: a project page mounts a notes and a files section per
     * department tab, and each asks.
     *
     * @return array<int, Carbon> department_id => expires_at
     */
    public function grantedLanes(User $user, int $projectId): array
    {
        $key = $user->id . ':' . $projectId;

        if (! array_key_exists($key, $this->grants)) {
            $expiresAt = NotesMention::where('project_id', $projectId)
                ->where('user_id', $user->id)
                ->whereNotNull('edit_link_opened_at')
                ->where('edit_expires_at', '>', now())
                ->max('edit_expires_at');

            $this->grants[$key] = $expiresAt
                ? array_fill_keys($this->userDepartmentIds($user), Carbon::parse($expiresAt))
                : [];
        }

        return $this->grants[$key];
    }

    /** When this user's mention access to this lane ends; null when they have none. */
    public function editableUntil(?User $user, $projectId, $departmentId): ?Carbon
    {
        if (! $user || ! $projectId || ! $departmentId) {
            return null;
        }

        $until = $this->grantedLanes($user, (int) $projectId)[(int) $departmentId] ?? null;

        // The memo can outlive the moment (a long-running process).
        return $until && $until->isFuture() ? $until : null;
    }
}
