<?php

namespace App\Services;

use App\Models\Department;
use App\Models\DepartmentNote;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\ProjectGuestLink;
use App\Models\Task;
use App\Models\User;
use App\Notifications\ProjectGuestLinkNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Guest links (client, 2026-12-15): an outside sub-contractor without a CRM
 * user gets a link to ONE project's activity - the department notes, the
 * department fields and the files - read-only. See docs/guest-links.md.
 *
 * What a guest never sees: prices, finance, costs, invoices, transactions, the
 * customer's phone and email, Zones (funding) notes and files, emails, tickets,
 * and the department fields in NEVER_SHOWN. The guest page is plain server
 * rendered HTML with no form and no Livewire, so nothing can be changed.
 */
class ProjectGuestLinkService
{
    /** Expiry choices offered when a link is made: days => label (null = never). */
    public const EXPIRY_CHOICES = [
        7 => '7 days',
        30 => '30 days',
        90 => '90 days',
        0 => 'No expiry',
    ];

    public const DEFAULT_EXPIRY_DAYS = 30;

    /** Archived: not a lane a project's activity is kept in (as on the project page). */
    private const HIDDEN_DEPARTMENT_ID = 9;

    /**
     * Department fields a guest never sees, whatever the department: the
     * permit fee is money, and the sub-contractor fields name the company and
     * person the CRM assigned - not the guest's business.
     */
    public const NEVER_SHOWN = ['actual_permit_fee', 'sub_contractor_id', 'sub_contractor_user_id'];

    /**
     * The department fields shown to a guest, by department id: column =>
     * [label, type, condition]. Mirrors the project page's read-only fields
     * (livewire/project/project-fields/view-fields) minus NEVER_SHOWN.
     * A condition names a column that must read "yes" for the field to show.
     */
    private const FIELDS = [
        1 => [
            'utility_company' => ['Utility Company', 'text', null],
            'utility_bill_required' => ['Utility Bill Uploaded', 'text', null],
            'hoa' => ['HOA', 'text', null],
            'hoa_phone_number' => ['HOA Phone Number', 'text', 'hoa'],
            'ahj' => ['AHJ', 'text', null],
            'ahj_website_url' => ['AHJ Website URL', 'url', null],
        ],
        2 => [
            'site_survey_link' => ['Site Survey Link', 'url', null],
        ],
        3 => [
            'adders_approve_checkbox' => ['Adders Approved', 'text', null],
            'mpu_required' => ['MPU Required', 'text', null],
            'meter_spot_request_date' => ['Meter Spot Request Date', 'date', 'mpu_required'],
            'meter_spot_request_number' => ['Meter Spot Request Number', 'text', 'mpu_required'],
        ],
        4 => [
            'permitting_submittion_date' => ['Permit Submission Date', 'date', null],
            'permitting_approval_date' => ['Permit Approval Date', 'date', null],
            'fire_review_required' => ['Fire Review Required', 'yesno', null],
        ],
        5 => [
            'solar_install_date' => ['Solar Install Date', 'date', null],
            'battery_install_date' => ['Battery Install Date', 'date', null],
            'mpu_install_date' => ['MPU Install Date', 'date', 'mpu_required'],
            'meter_spot_result' => ['Meter Spot Result', 'text', 'mpu_required'],
            'hoa_approval_request_date' => ['HOA Approval Request Date', 'date', 'hoa'],
            'hoa_approval_date' => ['HOA Approval Date', 'date', 'hoa'],
            'monitoring_link' => ['Monitoring Link', 'url', null],
        ],
        6 => [
            'rough_inspection_date' => ['Rough Inspection Date', 'date', null],
            'final_inspection_date' => ['Final Inspection Date', 'date', null],
            'inspection_approval_date' => ['Inspection Approval Date', 'date', null],
        ],
        7 => [
            'pto_submission_date' => ['PTO Submission Date', 'date', null],
            'pto_approval_date' => ['PTO Approval Date', 'date', null],
        ],
        8 => [
            'coc_packet_mailed_out_date' => ['COC Packet', 'text', null],
        ],
        10 => [
            'system_activation_date' => ['System Activation Date', 'date', null],
        ],
    ];

    /** Project-wide file groups, shown in their own sections (as on the project page). */
    public const FILE_GROUPS = [
        ProjectFile::CATEGORY_UTILITY_BILL => 'Utility Bills',
        ProjectFile::CATEGORY_FIRE_REVIEW => 'Fire Approval Documents',
    ];

    /**
     * Make a link. Returns the link; its token is read back with token().
     */
    public function create(Project $project, ?User $creator, ?string $guestName, ?int $expiresInDays): ProjectGuestLink
    {
        $token = Str::random(48);
        $days = $expiresInDays ?? self::DEFAULT_EXPIRY_DAYS;

        $link = ProjectGuestLink::create([
            'project_id' => $project->id,
            'token_hash' => ProjectGuestLink::hashToken($token),
            'token_encrypted' => Crypt::encryptString($token),
            'guest_name' => $this->clean($guestName),
            'expires_at' => $days > 0 ? now()->addDays($days)->endOfDay() : null,
            'created_by' => $creator?->id,
        ]);

        activity('project')
            ->performedOn($project)
            ->causedBy($creator)
            ->setEvent('guest_link')
            ->withProperties(['guest_link_id' => $link->id, 'expires_at' => $link->expires_at?->toDateTimeString()])
            ->log(sprintf(
                '%s created a guest link%s (%s).',
                $creator?->name ?? 'Someone',
                $link->guest_name ? ' for '.$link->guest_name : '',
                $link->expires_at ? 'expires '.$link->expires_at->format('M j, Y') : 'no expiry'
            ));

        return $link;
    }

    public function url(ProjectGuestLink $link): string
    {
        return route('guest.project', ['token' => $link->token()]);
    }

    /**
     * The link a token opens, or null when it does not exist, is revoked or
     * expired, or its project is gone. Callers answer null with a plain 404.
     */
    public function resolve(string $token): ?ProjectGuestLink
    {
        if (strlen($token) < 20 || strlen($token) > 100) {
            return null;
        }

        $link = ProjectGuestLink::query()
            ->usable()
            ->where('token_hash', ProjectGuestLink::hashToken($token))
            ->first();

        if (! $link || ! $link->project) {
            return null;
        }

        return $link;
    }

    public function revoke(ProjectGuestLink $link, ?User $user): void
    {
        if ($link->isRevoked()) {
            return;
        }

        $link->update(['revoked_at' => now(), 'revoked_by' => $user?->id]);

        activity('project')
            ->performedOn($link->project)
            ->causedBy($user)
            ->setEvent('guest_link')
            ->withProperties(['guest_link_id' => $link->id])
            ->log(sprintf('%s revoked the guest link%s.', $user?->name ?? 'Someone', $link->guest_name ? ' for '.$link->guest_name : ''));
    }

    /** Email the link to an outside address (no CRM user behind it). */
    public function send(ProjectGuestLink $link, string $email, ?User $sender): void
    {
        Notification::route('mail', $email)->notify(new ProjectGuestLinkNotification($link, $sender?->name));

        $link->update(['last_sent_to' => $email]);

        activity('project')
            ->performedOn($link->project)
            ->causedBy($sender)
            ->setEvent('guest_link')
            ->withProperties(['guest_link_id' => $link->id, 'email' => $email])
            ->log(sprintf('%s emailed the guest link to %s.', $sender?->name ?? 'Someone', $email));
    }

    /** Count an open, and log it with the visitor's IP (the access log). */
    public function recordOpen(ProjectGuestLink $link, ?string $ip, ?ProjectFile $file = null): void
    {
        if (! $file) {
            DB::table('project_guest_links')->where('id', $link->id)->update([
                'last_opened_at' => now(),
                'open_count' => DB::raw('open_count + 1'),
            ]);
        }

        activity('guest_link')
            ->performedOn($link->project)
            ->setEvent($file ? 'guest_file' : 'guest_open')
            ->withProperties(array_filter([
                'guest_link_id' => $link->id,
                'ip' => $ip,
                'file_id' => $file?->id,
            ]))
            ->log($file
                ? sprintf('Guest link%s downloaded %s.', $link->guest_name ? ' ('.$link->guest_name.')' : '', $file->header_text ?: $file->filename)
                : sprintf('Guest link%s opened the project.', $link->guest_name ? ' ('.$link->guest_name.')' : ''));
    }

    /**
     * Everything the guest page shows, built from the database directly.
     *
     * @return array{departments: Collection, notes: Collection, files: Collection, groups: array, fields: array}
     */
    public function pageData(Project $project): array
    {
        $notes = DepartmentNote::with('user:id,name')
            ->where('project_id', $project->id)
            ->where('notes', '!=', '')
            ->orderByDesc('id')
            ->get()
            ->groupBy('department_id');

        $files = ProjectFile::where('project_id', $project->id)
            ->ungrouped()
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('department_id');

        $groups = [];

        foreach (self::FILE_GROUPS as $category => $title) {
            $groupFiles = ProjectFile::where('project_id', $project->id)
                ->category($category)
                ->orderByDesc('created_at')
                ->get();

            if ($groupFiles->isNotEmpty()) {
                $groups[$title] = $groupFiles;
            }
        }

        // Every department the project has been in, plus any that holds notes
        // or files for it; never Archived.
        $departmentIds = Task::where('project_id', $project->id)->pluck('department_id')
            ->merge($notes->keys())
            ->merge($files->keys())
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->reject(fn ($id) => $id === self::HIDDEN_DEPARTMENT_ID);

        $departments = Department::whereIn('id', $departmentIds)->get(['id', 'name']);

        $fields = [];

        foreach ($departments as $department) {
            $fields[$department->id] = $this->fieldsFor($project, (int) $department->id);
        }

        return [
            'departments' => $departments,
            'notes' => $notes,
            'files' => $files,
            'groups' => $groups,
            'fields' => $fields,
        ];
    }

    /**
     * One department's fields as label/value pairs for the guest.
     *
     * @return array<int, array{label: string, value: string, type: string}>
     */
    public function fieldsFor(Project $project, int $departmentId): array
    {
        $rows = [];

        foreach (self::FIELDS[$departmentId] ?? [] as $column => [$label, $type, $condition]) {
            if (in_array($column, self::NEVER_SHOWN, true)) {
                continue;
            }

            if ($condition !== null && strtolower(trim((string) $project->{$condition})) !== 'yes') {
                continue;
            }

            $raw = $project->{$column};

            $value = match ($type) {
                'yesno' => $raw === null || $raw === '' ? '' : ((int) $raw === 1 ? 'Yes' : 'No'),
                'date' => $this->formatDate($raw),
                default => trim((string) $raw),
            };

            $rows[] = ['label' => $label, 'value' => $value, 'type' => $type];
        }

        return $rows;
    }

    /** A file of this project only; anything else is not found. */
    public function fileFor(ProjectGuestLink $link, int $fileId): ?ProjectFile
    {
        return ProjectFile::where('project_id', $link->project_id)->find($fileId);
    }

    /** Only http(s) links are made clickable on the guest page. */
    public static function safeUrl(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $value)) {
            $value = 'https://'.$value;
        }

        return preg_match('#^https?://#i', $value) && filter_var($value, FILTER_VALIDATE_URL) ? $value : null;
    }

    private function formatDate($value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            return \Illuminate\Support\Carbon::parse($value)->format('M j, Y');
        } catch (\Throwable) {
            return (string) $value;
        }
    }

    private function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 120);
    }
}
