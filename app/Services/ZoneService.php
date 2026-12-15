<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectZoneDate;
use App\Models\ProjectZoneMovement;
use App\Models\Zone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Zones module's brain - see docs/zones.md.
 *
 * Zones are a funding-side pipeline that runs beside the department pipeline
 * and never writes to it. Two things happen on their own: a project arriving
 * in Engineering with no zone yet is enrolled at Pre NTP, and the first time
 * its Permit Approval Date is entered a Pre NTP project moves to NTP. Every
 * other zone change is the Funding Manager's manual move.
 */
class ZoneService
{
    /** What a tab field writes: a `projects` column, or a zone's row in project_zone_dates. */
    public const FIELD_COLUMN = 'column';

    public const FIELD_APPROVAL = 'approval_date';

    public const FIELD_SUBMITTAL = 'submittal_date';

    /** Zones in board order, memoised for the request. */
    private ?Collection $zones = null;

    /** @return Collection<int, Zone> keyed by slug */
    public function zones(): Collection
    {
        if ($this->zones === null) {
            $this->zones = Zone::ordered()->get()->keyBy('slug');
        }

        return $this->zones;
    }

    public function zoneBySlug(string $slug): ?Zone
    {
        return $this->zones()->get($slug);
    }

    /** The lanes the board draws as columns. Pre NTP and Archived are not. */
    public function boardZones(): Collection
    {
        return $this->zones()->filter(fn (Zone $zone) => $zone->show_in_list)->values();
    }

    /**
     * The zones kept off the columns (`show_in_list = 0`): each is a box the
     * board opens from its own button - Pre NTP, then Archived.
     */
    public function boxedZones(): Collection
    {
        return $this->zones()->reject(fn (Zone $zone) => $zone->show_in_list)->values();
    }

    public function archiveZone(): ?Zone
    {
        return $this->zoneBySlug(config('zones.archived_zone', 'archived'));
    }

    /** Every lane a move dropdown may offer, archive included. */
    public function movableZones(): Collection
    {
        return $this->zones()->values();
    }

    /**
     * A project arrived in a department. Enrolls it at Pre NTP when that
     * department is Engineering (from wherever it came) and it has no zone
     * yet; otherwise does nothing. Safe to call after every department change.
     * A project that already has a zone is never touched, so a department move
     * can never pull a zone backwards.
     */
    public function handleDepartmentArrival(Project $project, ?int $departmentId = null): void
    {
        $departmentId = $departmentId ?? $project->department_id;

        if ($project->zone_id || (int) $departmentId !== (int) config('zones.entry.department_id')) {
            return;
        }

        $this->enroll($project);
    }

    /**
     * The Permit Approval Date was just entered for the first time (the caller
     * checks it went from empty to filled). A project sitting in Pre NTP moves
     * to NTP, which puts it on the board as a card.
     *
     * Left alone: a project in any other zone (or none) - this never pulls a
     * zone backwards or overrides the Funding Manager - and one that has been
     * in NTP before, so clearing and re-entering the date moves nothing.
     */
    public function handlePermitApproval(Project $project): bool
    {
        $rule = config('zones.permit_approval');
        $from = $this->zoneBySlug($rule['from'] ?? 'pre_ntp');
        $to = $this->zoneBySlug($rule['to'] ?? 'ntp');

        if (! $from || ! $to || (int) $project->zone_id !== (int) $from->id) {
            return false;
        }

        $beenThere = ProjectZoneMovement::where('project_id', $project->id)
            ->where('to_zone_id', $to->id)
            ->exists();

        if ($beenThere) {
            return false;
        }

        $this->applyMove($project, $to, null, 'Permit Approval Date entered.', true);

        return true;
    }

    /**
     * Is this project's finance option kept off the board ("Show in Zones" =
     * No, e.g. Cash)? Such a project is never enrolled or backfilled.
     */
    public function keptOffZones(Project $project): bool
    {
        return ! Project::query()->whereKey($project->id)->shownInZones()->exists();
    }

    /** Pull a project into the module at its entry zone - unless its finance option is kept off. */
    public function enroll(Project $project): void
    {
        if ($project->zone_id || $this->keptOffZones($project)) {
            return;
        }

        $zone = $this->zoneBySlug(config('zones.entry.zone', 'pre_ntp'));

        if (! $zone) {
            return;
        }

        $this->applyMove($project, $zone, null, 'Enrolled in Zones.', true);
    }

    /**
     * The Funding Manager's own move. Returns false when the target zone does
     * not exist or the project is already sitting in it.
     */
    public function move(Project $project, int $zoneId, ?string $note = null, ?int $userId = null): bool
    {
        $zone = $this->zones()->firstWhere('id', $zoneId);

        if (! $zone || (int) $project->zone_id === (int) $zone->id) {
            return false;
        }

        $this->applyMove($project, $zone, $userId ?? auth()->id(), $note, false);

        return true;
    }

    /**
     * Where a project already down the pipeline belongs on the funding board,
     * from the department it is in. Only the one-off catch-up uses this - the
     * automatic rules above are unchanged and still decide everything that
     * happens from now on.
     */
    public function backfillZoneFor(int $departmentId): ?Zone
    {
        if (in_array($departmentId, (array) config('zones.backfill.skip_departments', []), true)) {
            return null;
        }

        $slug = config('zones.backfill.departments.'.$departmentId);

        return $slug ? $this->zoneBySlug($slug) : null;
    }

    /**
     * Place a project that has no zone yet, as part of the catch-up. A project
     * the Funding Manager has already placed is left exactly where it is.
     *
     * @param  \DateTimeInterface|null  $enteredAt  when it reached this stage,
     *                                              so the board's "in this zone"
     *                                              reads from the real date
     */
    public function backfill(Project $project, Zone $zone, ?\DateTimeInterface $enteredAt = null, ?string $note = null): bool
    {
        if ($project->zone_id || $this->keptOffZones($project)) {
            return false;
        }

        // Placing old work on the board is not the project reaching the zone
        // now, so it raises no "Moved into" finance milestone.
        $this->applyMove($project, $zone, null, $note ?? 'Enrolled in Zones.', true, $enteredAt, false);

        return true;
    }

    /** The project's own approval date for a zone, as Y-m-d, or null. */
    public function approvalDate(Project $project, Zone $zone): ?string
    {
        return $this->zoneDate($project, $zone, self::FIELD_APPROVAL);
    }

    /** The date the project's paperwork for a zone was submitted, as Y-m-d, or null. */
    public function submittalDate(Project $project, Zone $zone): ?string
    {
        return $this->zoneDate($project, $zone, self::FIELD_SUBMITTAL);
    }

    /** File (or clear, with null) a zone's submittal date. A record only: nothing fires on it. */
    public function setSubmittalDate(Project $project, Zone $zone, ?string $date): void
    {
        ProjectZoneDate::updateOrCreate(
            ['project_id' => $project->id, 'zone_id' => $zone->id],
            ['submittal_date' => $date]
        );
    }

    /**
     * Every field a zone's tab collects, in the order the tab shows them, keyed
     * by the form input it posts under:
     *
     *  1. the `projects` columns in `zones.zone_fields` (M1: NTP Approval Date);
     *  2. an earlier zone's approval date that `zones.approval_date_tab` sends
     *     to this tab (M2: M1 Approval Date);
     *  3. this zone's own submittal date (`has_submittal_date`);
     *  4. this zone's own approval date, unless it is collected elsewhere.
     *
     * A zone date always belongs to the zone it is named after (`zone`), not to
     * the tab showing it, so moving where a date is typed never changes which
     * finance milestone it fires.
     *
     * @return array<string, array{kind: string, label: string, type: string, column?: string, zone?: Zone}>
     */
    public function tabFields(Zone $tab): array
    {
        $fields = [];

        foreach ($this->fieldsFor($tab) as $column => $field) {
            $fields[$column] = [
                'kind' => self::FIELD_COLUMN,
                'column' => $column,
                'label' => $field['label'] ?? $column,
                'type' => $field['type'] ?? 'text',
            ];
        }

        foreach ($this->movableZones() as $zone) {
            if ($zone->id !== $tab->id && $zone->collectsApprovalDate() && $this->approvalTabSlug($zone) === $tab->slug) {
                $fields[$this->zoneDateInput($zone, self::FIELD_APPROVAL)] = $this->zoneDateField($zone, self::FIELD_APPROVAL);
            }
        }

        if ($tab->collectsSubmittalDate()) {
            $fields[$this->zoneDateInput($tab, self::FIELD_SUBMITTAL)] = $this->zoneDateField($tab, self::FIELD_SUBMITTAL);
        }

        if ($tab->collectsApprovalDate() && $this->approvalTabSlug($tab) === $tab->slug) {
            $fields[$this->zoneDateInput($tab, self::FIELD_APPROVAL)] = $this->zoneDateField($tab, self::FIELD_APPROVAL);
        }

        return $fields;
    }

    /**
     * The fields still empty that keep a project from moving to $target by hand
     * (client, 2026-12-15): moving FORWARD out of a zone needs that zone's own
     * tab fields filled (NTP: NTP Submittal Date; M1: NTP Approval Date + M1
     * Submittal Date; M2: M1 Approval, M2 Submittal and M2 Approval Date).
     * Moving back, and moving to the archive, need nothing - like a department
     * move. The automatic moves (enrolment, Permit Approval -> NTP, backfills)
     * do not ask: only ZoneController::move does.
     *
     * Keyed by input name, in tab order.
     *
     * @return array<string, array{kind: string, label: string, type: string, column?: string, zone?: Zone}>
     */
    public function fieldsNeededToMove(Project $project, Zone $target): array
    {
        $current = $project->zone_id ? $this->zones()->firstWhere('id', (int) $project->zone_id) : null;

        if (! $current || $target->isArchive() || (int) $target->order <= (int) $current->order) {
            return [];
        }

        return array_filter(
            $this->tabFields($current),
            fn (array $field) => trim((string) $this->tabFieldValue($project, $field)) === ''
        );
    }

    /** What a tab field holds for this project now, as stored (Y-m-d for a date). */
    public function tabFieldValue(Project $project, array $field): ?string
    {
        if ($field['kind'] === self::FIELD_COLUMN) {
            $value = $project->{$field['column']};

            return $field['type'] === 'date' && ! empty($value)
                ? Carbon::parse($value)->format('Y-m-d')
                : ($value === null ? null : (string) $value);
        }

        return $this->zoneDate($project, $field['zone'], $field['kind']);
    }

    /** The slug of the tab that collects a zone's approval date. */
    private function approvalTabSlug(Zone $zone): string
    {
        return (string) config('zones.approval_date_tab.'.$zone->slug, $zone->slug);
    }

    /** `zone_m1_approval_date`, `zone_ntp_submittal_date`, ... */
    private function zoneDateInput(Zone $zone, string $kind): string
    {
        return 'zone_'.$zone->slug.'_'.$kind;
    }

    private function zoneDateField(Zone $zone, string $kind): array
    {
        return [
            'kind' => $kind,
            'zone' => $zone,
            'label' => $kind === self::FIELD_APPROVAL ? $zone->approvalDateLabel() : $zone->submittalDateLabel(),
            'type' => 'date',
        ];
    }

    private function zoneDate(Project $project, Zone $zone, string $kind): ?string
    {
        $date = ProjectZoneDate::where('project_id', $project->id)
            ->where('zone_id', $zone->id)
            ->value($kind);

        return $date ? Carbon::parse($date)->format('Y-m-d') : null;
    }

    /**
     * File (or clear, with null) a zone's approval date for a project. Filing it
     * fires the finance milestones that wait on that zone's date.
     */
    public function setApprovalDate(Project $project, Zone $zone, ?string $date): void
    {
        ProjectZoneDate::updateOrCreate(
            ['project_id' => $project->id, 'zone_id' => $zone->id],
            ['approval_date' => $date]
        );

        if ($date !== null) {
            app(FinanceMilestoneService::class)->triggerZoneDate($project, $zone);
        }
    }

    /**
     * The project fields a zone's own tab collects, keyed by column name. Empty
     * for every zone that collects nothing - which is all of them but NTP.
     *
     * @return array<string, array{label: string, type: string}>
     */
    public function fieldsFor(Zone $zone): array
    {
        $fields = config('zones.zone_fields.'.$zone->slug, []);

        return is_array($fields) ? $fields : [];
    }

    /**
     * Write the move: the project's current zone, the clock the board's "days in
     * zone" reads, and the history row the zone tabs are built from.
     */
    private function applyMove(Project $project, Zone $zone, ?int $userId, ?string $note, bool $isAuto, ?\DateTimeInterface $enteredAt = null, bool $fireMilestones = true): void
    {
        $fromZoneId = $project->zone_id;
        $enteredAt = $enteredAt ?? now();

        DB::transaction(function () use ($project, $zone, $fromZoneId, $userId, $note, $isAuto, $enteredAt) {
            $project->forceFill([
                'zone_id' => $zone->id,
                'zone_entered_at' => $enteredAt,
            ])->save();

            ProjectZoneMovement::create([
                'project_id' => $project->id,
                'from_zone_id' => $fromZoneId,
                'to_zone_id' => $zone->id,
                'user_id' => $userId,
                'note' => $note,
                'is_auto' => $isAuto,
            ]);
        });

        $actor = $userId ? (optional(auth()->user())->name ?? 'A user') : 'The system';

        activity('project')
            ->performedOn($project)
            ->causedBy($userId ? auth()->user() : null)
            ->setEvent('updated')
            ->withProperties([
                'from_zone_id' => $fromZoneId,
                'to_zone_id' => $zone->id,
                'note' => $note,
                'is_auto' => $isAuto,
            ])
            ->log("{$actor} moved the project to the {$zone->name} zone.");

        // A finance milestone may be paid on reaching this zone. It never holds
        // the move up - the move is already written - and fires once at most.
        if ($fireMilestones) {
            app(FinanceMilestoneService::class)->triggerZoneEntered($project, $zone);
        }
    }

    /** A project's zone history, newest first. */
    public function history(Project $project): Collection
    {
        return ProjectZoneMovement::with('fromZone', 'toZone', 'user')
            ->where('project_id', $project->id)
            ->orderByDesc('id')
            ->get();
    }

    /** Whole days the project has been sitting in its current zone. */
    public function daysInZone(Project $project): int
    {
        if (! $project->zone_entered_at) {
            return 0;
        }

        return (int) $project->zone_entered_at->startOfDay()->diffInDays(now()->startOfDay());
    }
}
