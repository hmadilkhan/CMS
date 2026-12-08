<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Project;
use App\Support\PhoneNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Projects with the same customer name, told apart by a Site Label.
 *
 * A project's name is "First-Last", or "First-Last - <Site Label>" when it has
 * one ("Maria-Lopez - Oak Street"). The label is required as soon as another
 * live project already carries that first + last name, and two projects with
 * the same name may not share a label. A NEW project whose name is taken gets
 * its street when no label is typed. Existing projects are never relabelled:
 * on edit the label is optional, so an older project keeps its name until
 * somebody types one for it; its #code sets it apart meanwhile.
 *
 * Names are compared on letters only, case ignored: "Shu Hui-Yang" is
 * "Shu Hui Yang".
 */
class ProjectSiteLabelService
{
    public const MAX_LENGTH = 60;

    /** "4821 Oak Street" -> "Oak Street"; "5475N Sepulveda Ave" -> "Sepulveda Ave". */
    public static function shortStreet(?string $street): string
    {
        $short = trim((string) preg_replace('/^\s*\d+[A-Za-z]?\s+/', '', (string) $street));

        return Str::limit($short, self::MAX_LENGTH, '');
    }

    /** The stored project name: First-Last, plus " - <label>" when there is one. */
    public static function projectName(?string $first, ?string $last, ?string $label): string
    {
        $label = trim((string) $label);

        return trim((string) $first).'-'.trim((string) $last).($label !== '' ? ' - '.$label : '');
    }

    public static function nameKey(?string $first, ?string $last): string
    {
        return Str::lower((string) preg_replace('/[^A-Za-z]/', '', (string) $first.(string) $last));
    }

    /**
     * Live projects whose customer has this first + last name, oldest first.
     *
     * @return Collection<int, Project>
     */
    public function sameName(?string $first, ?string $last, ?int $exceptProjectId = null): Collection
    {
        $key = self::nameKey($first, $last);
        $first = trim((string) $first);
        $last = trim((string) $last);

        if (strlen($key) < 2 || $first === '' || $last === '') {
            return collect();
        }

        // Narrow on the initials in SQL, compare the full name in PHP so the
        // rule (letters only, case ignored) holds on any database.
        return Project::with(['customer', 'department'])
            ->when($exceptProjectId, fn ($q) => $q->where('projects.id', '!=', $exceptProjectId))
            ->whereHas('customer', fn ($q) => $q
                ->where('first_name', 'like', mb_substr($first, 0, 1).'%')
                ->where('last_name', 'like', mb_substr($last, 0, 1).'%'))
            ->orderBy('projects.id')
            ->get()
            ->filter(fn (Project $p) => self::nameKey($p->customer?->first_name, $p->customer?->last_name) === $key)
            ->values();
    }

    /**
     * The label each project of a same-name group would carry: its own, or (if
     * it has none) its short street, unless that is taken. Only the
     * projects:site-labels command uses it - saving a project never relabels
     * the others.
     *
     * @param  Collection<int, Project>  $sameName
     * @return array<int, string|null> project id => label
     */
    public function plannedLabels(Collection $sameName): array
    {
        $planned = [];
        $used = [];

        foreach ($sameName as $project) {
            if (filled($project->site_label)) {
                $planned[$project->id] = $project->site_label;
                $used[Str::lower($project->site_label)] = true;
            }
        }

        foreach ($sameName as $project) {
            if (filled($project->site_label)) {
                continue;
            }

            $label = self::shortStreet($project->customer?->street);

            if ($label === '' || isset($used[Str::lower($label)])) {
                $planned[$project->id] = null;

                continue;
            }

            $planned[$project->id] = $label;
            $used[Str::lower($label)] = true;
        }

        return $planned;
    }

    /**
     * Why this label cannot be saved for a project of this name, or null.
     */
    public function labelError(?string $first, ?string $last, ?string $label, ?int $exceptProjectId = null, bool $required = true): ?string
    {
        $sameName = $this->sameName($first, $last, $exceptProjectId);

        if ($sameName->isEmpty()) {
            return null;
        }

        $name = trim($first.' '.$last);
        $label = trim((string) $label);

        if ($label === '') {
            if (! $required) {
                return null;
            }

            return 'Another project already uses the name '.$name.' (#'.$sameName->first()->code.'). Add a Site Label so they can be told apart, e.g. the street, "Unit A" or "ADU".';
        }

        foreach ($sameName as $project) {
            if (filled($project->site_label) && Str::lower($project->site_label) === Str::lower($label)) {
                return 'Another '.$name.' project (#'.$project->code.') is labelled "'.$project->site_label.'". Use a different Site Label, e.g. "2nd Deal" or "Unit B".';
            }
        }

        return null;
    }

    /**
     * The label a NEW project is saved with: the one typed, or - when its name
     * is already used and none was typed - its short street ("Pine Avenue").
     */
    public function labelForNewProject(?string $first, ?string $last, ?string $label, ?string $street): string
    {
        $label = trim((string) $label);

        if ($label === '' && $this->sameName($first, $last)->isNotEmpty()) {
            return self::shortStreet($street);
        }

        return $label;
    }

    /**
     * labelError() as a validation failure on the site_label field. Pass
     * $required = false when editing an existing project: an older project
     * keeps its name unless somebody types a label for it.
     */
    public function validateLabel(?string $first, ?string $last, ?string $label, ?int $exceptProjectId = null, bool $required = true): void
    {
        if ($error = $this->labelError($first, $last, $label, $exceptProjectId, $required)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['site_label' => $error]);
        }
    }

    /**
     * Every live project sharing the name, email or phone, with the reasons.
     *
     * @return Collection<int, array{project: Project, reasons: array<int, string>}>
     */
    public function matches(?string $first, ?string $last, ?string $email, ?string $phone, ?int $exceptProjectId = null): Collection
    {
        $found = [];

        foreach ($this->sameName($first, $last, $exceptProjectId) as $project) {
            $found[$project->id] = ['project' => $project, 'reasons' => ['Same name']];
        }

        $email = Str::lower(trim((string) $email));
        $digits = (string) PhoneNumber::digits($phone);
        // Stored phones are "(123) 123-9090"; older rows may still hold the bare digits.
        $phones = array_values(array_filter(array_unique([trim((string) $phone), (string) PhoneNumber::format($phone), $digits])));

        if ($email === '' && strlen($digits) < 10) {
            return collect($found)->values();
        }

        $contacts = Project::with(['customer', 'department'])
            ->when($exceptProjectId, fn ($q) => $q->where('projects.id', '!=', $exceptProjectId))
            ->whereHas('customer', function ($q) use ($email, $phones, $digits) {
                $q->where(function ($q) use ($email, $phones, $digits) {
                    if ($email !== '') {
                        $q->orWhereRaw('LOWER(TRIM(email)) = ?', [$email]);
                    }
                    if (strlen($digits) >= 10) {
                        $q->orWhereIn('phone', $phones);
                    }
                });
            })
            ->orderBy('projects.id')
            ->get();

        foreach ($contacts as $project) {
            $entry = $found[$project->id] ?? ['project' => $project, 'reasons' => []];

            if ($email !== '' && Str::lower(trim((string) $project->customer?->email)) === $email) {
                $entry['reasons'][] = 'Same email';
            }
            if (strlen($digits) >= 10 && PhoneNumber::digits($project->customer?->phone) === $digits) {
                $entry['reasons'][] = 'Same phone';
            }

            if ($entry['reasons']) {
                $found[$project->id] = $entry;
            }
        }

        return collect($found)->sortKeys()->values();
    }

    /** Whether this user may see a project's details (via its customer). */
    public function visibleTo($user, Project $project): bool
    {
        return Customer::accessibleBy($user, (int) $project->customer_id);
    }
}
