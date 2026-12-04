<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\NotesMention;
use App\Models\Project;
use App\Services\MentionLaneEditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * The "View Project" link of a mention email (and bell entry).
 *
 * It opens the project page and, while it is valid, lends the mentioned user
 * their own department's lane on it: they can add Notes and upload Files there
 * without the project moving (MentionLaneEditService). The link is signed, so
 * it cannot be altered, and works only for the user it was sent to - a
 * forwarded email opens nothing. Whether it has expired is read from the
 * mention (edit_expires_at), never from the link, so it can be changed later.
 *
 * When it has expired the project still opens, read-only, with a message
 * saying so: the user can still follow what they were mentioned about.
 */
class ProjectMentionLinkController extends Controller
{
    public function __invoke(Request $request, NotesMention $mention, MentionLaneEditService $lanes)
    {
        abort_unless(URL::hasCorrectSignature($request, false), 403, 'This link is not valid.');
        abort_unless((int) $mention->user_id === (int) $request->user()->id, 403, 'This link was sent to another user.');

        $project = Project::findOrFail($mention->project_id);
        $expiresAt = $mention->edit_expires_at;

        if (! $expiresAt || $expiresAt->isPast()) {
            return redirect()->route('projects.show', ['project' => $project->id])->with('mention_link', [
                'type' => 'warning',
                'message' => 'This mention link expired'
                    . ($expiresAt ? ' on ' . $expiresAt->format('M j, Y g:i A') : '')
                    . '. You can still view the project, but its notes and files are read-only for you. Ask to be mentioned again if you still need to add to them.',
            ]);
        }

        $lanes->open($mention);

        // Pipeline order (Department's global scope), so the first is the tab opened.
        $departments = Department::whereIn('id', $lanes->userDepartmentIds($request->user()))
            ->get(['id', 'name', 'sort_order']);

        if ($departments->isEmpty()) {
            return redirect()->route('projects.show', ['project' => $project->id]);
        }

        return redirect()
            ->route('projects.show', ['project' => $project->id, 'department' => $departments->first()->id])
            ->with('mention_link', [
                'type' => 'info',
                'message' => 'You were mentioned on this project. You can add notes and upload files in '
                    . $departments->pluck('name')->implode(', ')
                    . ' until ' . $expiresAt->format('M j, Y g:i A') . ', without the project moving there.',
            ]);
    }
}
