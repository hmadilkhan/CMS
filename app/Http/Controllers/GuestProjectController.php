<?php

namespace App\Http\Controllers;

use App\Services\ProjectGuestLinkService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The guest side: no login, a token in the URL. Read-only by construction -
 * GET routes only, plain HTML, no form and no Livewire component.
 *
 * Any bad, revoked or expired token, and any file that is not this project's,
 * answers the same 404, so nothing can be learned by guessing.
 */
class GuestProjectController extends Controller
{
    /** Inline in the browser; anything else downloads. */
    private const INLINE_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp'];

    public function __construct(private ProjectGuestLinkService $links)
    {
    }

    public function show(Request $request, string $token): Response
    {
        $link = $this->links->resolve($token);

        if (! $link) {
            return $this->notFound();
        }

        $this->links->recordOpen($link, $request->ip());

        $project = $link->project()->with('customer:id,street,city,state,zipcode', 'department:id,name')->first();

        return $this->guarded(response()->view('guest.project', [
            'link' => $link,
            'token' => $token,
            'project' => $project,
            ...$this->links->pageData($project),
        ]));
    }

    public function file(Request $request, string $token, int $file): Response
    {
        $link = $this->links->resolve($token);
        $projectFile = $link ? $this->links->fileFor($link, $file) : null;
        $name = $projectFile ? basename((string) $projectFile->filename) : '';
        $path = 'projects/'.$name;

        if (! $projectFile || $name === '' || ! Storage::disk('public')->exists($path)) {
            return $this->notFound();
        }

        $this->links->recordOpen($link, $request->ip(), $projectFile);

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $downloadName = $projectFile->header_text ?: $name;

        if (! str_contains($downloadName, '.') && $extension !== '') {
            $downloadName .= '.'.$extension;
        }

        $absolute = Storage::disk('public')->path($path);

        $response = in_array($extension, self::INLINE_EXTENSIONS, true)
            ? response()->file($absolute, ['Content-Disposition' => 'inline; filename="'.addcslashes($downloadName, '"\\').'"'])
            : response()->download($absolute, $downloadName);

        return $this->guarded($response);
    }

    private function notFound(): Response
    {
        return $this->guarded(response()->view('guest.invalid', [], 404));
    }

    /** Never indexed, cached by a shared cache, or leaked through a Referer. */
    private function guarded(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
