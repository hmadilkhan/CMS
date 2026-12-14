<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectGuestLink;
use App\Services\ProjectGuestLinkService;
use App\Services\ProjectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Staff side of guest links: make one, email it, revoke it. Gated by the
 * "Project Guest Links" permission (route) and by the user's own access to the
 * project - a link never reaches further than its maker can see.
 */
class ProjectGuestLinkController extends Controller
{
    public function __construct(private ProjectGuestLinkService $links)
    {
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate([
            'guest_name' => ['nullable', 'string', 'max:120'],
            'expires_in' => ['required', 'integer', Rule::in(array_keys(ProjectGuestLinkService::EXPIRY_CHOICES))],
            'email' => ['nullable', 'email', 'max:190'],
        ]);

        $link = $this->links->create($project, $request->user(), $validated['guest_name'] ?? null, (int) $validated['expires_in']);

        $message = 'Guest link created. Copy it below.';

        if (! empty($validated['email'])) {
            if (! $this->trySend($link, $validated['email'], $request)) {
                return $this->backToProject($project, 'Guest link created, but the email could not be sent. Copy the link below instead.', $link, 'warning');
            }

            $message = 'Guest link created and emailed to '.$validated['email'].'.';
        }

        return $this->backToProject($project, $message, $link);
    }

    public function send(Request $request, ProjectGuestLink $link): RedirectResponse
    {
        $this->authorizeProject($link->project);

        $validated = $request->validate(['email' => ['required', 'email', 'max:190']]);

        if (! $link->isUsable()) {
            return $this->backToProject($link->project, 'This guest link is '.strtolower($link->statusLabel()).' and cannot be sent.', null, 'danger');
        }

        if (! $this->trySend($link, $validated['email'], $request)) {
            return $this->backToProject($link->project, 'The email could not be sent. Copy the link instead.', $link, 'warning');
        }

        return $this->backToProject($link->project, 'Guest link emailed to '.$validated['email'].'.', $link);
    }

    public function revoke(Request $request, ProjectGuestLink $link): RedirectResponse
    {
        $this->authorizeProject($link->project);

        $this->links->revoke($link, $request->user());

        return $this->backToProject($link->project, 'Guest link revoked. It no longer opens the project.');
    }

    /** Mail is sent while the user waits; a mail server error must not lose the link. */
    private function trySend(ProjectGuestLink $link, string $email, Request $request): bool
    {
        try {
            $this->links->send($link, $email, $request->user());

            return true;
        } catch (\Throwable $e) {
            Log::warning('Guest link email failed.', ['guest_link_id' => $link->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function authorizeProject(?Project $project): void
    {
        abort_unless($project && app(ProjectService::class)->canAccessProject(auth()->user(), (int) $project->id), 403);
    }

    private function backToProject(Project $project, string $message, ?ProjectGuestLink $highlight = null, string $type = 'success'): RedirectResponse
    {
        return redirect()
            ->route('projects.show', $project)
            ->with('guest_link_notice', ['type' => $type, 'message' => $message, 'link_id' => $highlight?->id]);
    }
}
