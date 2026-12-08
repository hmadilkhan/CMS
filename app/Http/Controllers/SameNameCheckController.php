<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Project;
use App\Services\ProjectSiteLabelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer form's live duplicate check: which projects already have this
 * name, email or phone, whether a Site Label is needed, and what the project
 * will be called. Used by the customer and intake create/edit forms.
 *
 * A match the user may not open (another sales partner's customer) is counted
 * but not described, so the check never shows a name or address the rest of
 * the CRM would hide from them.
 */
class SameNameCheckController extends Controller
{
    public function __invoke(Request $request, ProjectSiteLabelService $labels): JsonResponse
    {
        $user = $request->user();

        abort_unless(
            $user->can('Create Customer') || $user->can('Edit Customer') || $user->hasAnyRole(['Sales Person', 'Sales Manager']),
            403
        );

        $data = $request->validate([
            'first_name' => ['nullable', 'string', 'max:191'],
            'last_name' => ['nullable', 'string', 'max:191'],
            'email' => ['nullable', 'string', 'max:191'],
            'phone' => ['nullable', 'string', 'max:40'],
            'street' => ['nullable', 'string', 'max:191'],
            'site_label' => ['nullable', 'string', 'max:191'],
            'label_touched' => ['nullable', 'boolean'],
            'customer_id' => ['nullable', 'integer'],
        ]);

        $exceptProjectId = null;
        if (! empty($data['customer_id']) && Customer::accessibleBy($user, (int) $data['customer_id'])) {
            $exceptProjectId = Project::where('customer_id', $data['customer_id'])->value('id');
        }

        $first = $data['first_name'] ?? '';
        $last = $data['last_name'] ?? '';
        $sameName = $labels->sameName($first, $last, $exceptProjectId);
        // On an edit form the project already exists and keeps its name unless
        // a label is typed: only a new project is given one.
        $editing = $exceptProjectId !== null;
        $required = $sameName->isNotEmpty() && ! $editing;

        $suggested = $required ? ProjectSiteLabelService::shortStreet($data['street'] ?? '') : '';
        $label = trim((string) ($data['site_label'] ?? ''));
        if (! ($data['label_touched'] ?? false) && $label === '') {
            $label = $suggested;
        }

        $visible = [];
        $hidden = 0;
        foreach ($labels->matches($first, $last, $data['email'] ?? '', $data['phone'] ?? '', $exceptProjectId) as $match) {
            $project = $match['project'];

            if (! $labels->visibleTo($user, $project)) {
                $hidden++;

                continue;
            }

            $visible[] = [
                'code' => $project->code,
                'name' => $project->display_name,
                'address' => trim(implode(', ', array_filter([$project->customer?->street, $project->customer?->city]))),
                'lane' => $project->department?->name,
                'status' => $project->task()->latest('id')->value('status'),
                'reasons' => $match['reasons'],
                'url' => route('projects.show', $project->id),
            ];
        }

        return response()->json([
            'matches' => $visible,
            'hidden' => $hidden,
            'same_name_count' => $sameName->count(),
            'label_required' => $required,
            'suggested_label' => $suggested,
            'label_error' => $labels->labelError($first, $last, $label, $exceptProjectId, $required),
            'editing' => $editing,
            'saved_as' => trim($first.' '.$last) !== '' ? trim(trim($first).' '.trim($last).($label !== '' ? ' - '.$label : '')) : null,
        ]);
    }
}
