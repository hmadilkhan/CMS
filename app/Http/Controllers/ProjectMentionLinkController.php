<?php

namespace App\Http\Controllers;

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
 * saying so (MentionLaneEditService::noticeFor): the user can still follow
 * what they were mentioned about.
 */
class ProjectMentionLinkController extends Controller
{
    public function __invoke(Request $request, NotesMention $mention, MentionLaneEditService $lanes)
    {
        abort_unless(URL::hasCorrectSignature($request, false), 403, 'This link is not valid.');
        abort_unless((int) $mention->user_id === (int) $request->user()->id, 403, 'This link was sent to another user.');

        $project = Project::findOrFail($mention->project_id);
        $query = ['project' => $project->id, 'mention' => $mention->id];

        if ($lanes->isActive($mention)) {
            $lanes->open($mention);

            if ($first = $lanes->userDepartments($request->user())->first()) {
                $query['department'] = $first->id;
            }
        }

        // The page words the notice from ?mention= and the mention's state,
        // not from a session flash: a request still running in another tab
        // (the projects list's AJAX) can save its older session over a flash.
        return redirect()->route('projects.show', $query);
    }
}
