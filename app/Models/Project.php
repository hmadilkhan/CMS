<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;

class Project extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    protected $with = ["files"];

    protected $casts = [
        'zone_entered_at' => 'datetime',
    ];

    // public function getActivitylogOptions(): LogOptions
    // {
    //     return LogOptions::defaults()
    //         ->logOnlyDirty()
    //         ->logAll()
    //         ->useLogName('project')
    //         ->setDescriptionForEvent(function (string $eventName) {
    //             $changedAttributes = collect($this->getDirty())->keys()->implode(', ');
    //             $userName = auth()->user() ? auth()->user()->name : 'System'; // Get user name or "System" if not available

    //             return "{$userName} has {$eventName} the project" .
    //                    ($changedAttributes ? " with the following updates: {$changedAttributes}" : ".");
    //         });
    // }

    public function customer()
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /**
     * The display name without its " - <Site Label>" ending, for places that
     * show the label on its own line (board card): "Maria Lopez".
     */
    public function getNameWithoutLabelAttribute(): string
    {
        $name = $this->display_name;
        $suffix = ' - '.trim((string) $this->site_label);

        return filled($this->site_label) && str_ends_with($name, $suffix)
            ? substr($name, 0, -strlen($suffix))
            : $name;
    }

    /**
     * The Monitoring Link (Installation field) as a URL safe to put in an href,
     * or null when there is none. Typed values often lack a scheme
     * ("mysolarweb.com/site/123"), so https:// is added; anything with a scheme
     * other than http(s) - javascript:, data: - is refused, and so is anything
     * that is not a link at all ("N/A", a bare site id).
     */
    public function getMonitoringUrlAttribute(): ?string
    {
        $link = trim((string) $this->monitoring_link);

        if ($link === '') {
            return null;
        }

        if (! preg_match('#^[a-z][a-z0-9+.\-]*:#i', $link)) {
            $link = 'https://'.ltrim($link, '/');
        }

        $scheme = strtolower((string) parse_url($link, PHP_URL_SCHEME));
        $host = parse_url($link, PHP_URL_HOST);

        // A host must look like a domain: the field also holds "N/A" and bare
        // site ids ("6381427"), which would otherwise open https://N/A.
        $isDomain = is_string($host)
            && preg_match('/^(?=.*[a-z])[a-z0-9-]+(\.[a-z0-9-]+)+$/i', $host);

        return in_array($scheme, ['http', 'https'], true) && $isDomain ? $link : null;
    }

    /** What sets the project apart under its name: "Oak Street · #1402", or "#1402". */
    public function getSiteLineAttribute(): string
    {
        return (filled($this->site_label) ? $this->site_label.' · ' : '').'#'.$this->code;
    }

    /**
     * The project name for display: "Carol-DuBois" reads "Carol DuBois".
     *
     * Project names are stored as first_name-last_name (plus an optional
     * " - <address>" suffix), and that stored value is left alone. Only the dash
     * that joins the customer's first and last name is replaced, so a hyphenated
     * surname ("Shu Hui-Yang") and the " - 61st Ave" suffix keep theirs.
     */
    public function getDisplayNameAttribute(): string
    {
        $name = (string) $this->project_name;
        $customer = $this->customer;

        if ($customer && filled($customer->first_name) && filled($customer->last_name)) {
            $joined = $customer->first_name.'-'.$customer->last_name;

            if (str_starts_with($name, $joined)) {
                return $customer->first_name.' '.$customer->last_name.substr($name, strlen($joined));
            }
        }

        // Name no longer matches the customer: drop the first dash between two words.
        return preg_replace('/(?<=\S)-(?=\S)/', ' ', $name, 1);
    }

    public function department()
    {
        return $this->belongsTo(Department::class)->withTrashed();
    }

    public function subdepartment()
    {
        return $this->belongsTo(SubDepartment::class, "sub_department_id", "id");
    }

    public function assignedPerson()
    {
        return $this->hasMany(Task::class, "project_id", "id")
            ->whereIn("status", ["In-Progress", "Hold", "Cancelled"])
            ->latest("id");
    }

    public function task()
    {
        return $this->hasMany(Task::class, "project_id", "id");
    }

    public function files()
    {
        return $this->hasMany(ProjectFile::class, "project_id", "id");
    }

    public function logs()
    {
        return $this->hasMany(ProjectCallLog::class, "project_id", "id");
    }

    public function notes()
    {
        // return $this->belongsTo(Task::class,"id","project_id")->orderBy("id","DESC")->take(1);
        return $this->hasOne(Task::class)->latestOfMany();
    }

    public function departmentnotes()
    {
        return $this->hasMany(DepartmentNote::class, "project_id", "id");
    }

    public function emails()
    {
        return $this->hasMany(Email::class, "project_id", "id");
    }

    public function salesPartnerUser()
    {
        return $this->belongsTo(User::class, "sales_partner_user_id", "id")->withTrashed();
    }
    public function subContractorUser()
    {
        return $this->belongsTo(User::class, "sub_contractor_user_id", "id")->withTrashed();
    }

    public function projectAcceptance()
    {
        // return $this->belongsTo(ProjectAcceptance::class, "id", "project_id")->latest();
        return $this->hasOne(ProjectAcceptance::class, 'project_id', 'id')->latest();
    }

    public function addersLocks()
    {
        return $this->hasMany(ProjectAddersLock::class, 'project_id', 'id');
    }

    public function invoiceDetails()
    {
        return $this->hasMany(ProjectInvoiceDetail::class, 'project_id', 'id');
    }

    /**
     * Moves that wait for an invoice, by department name: a project leaves
     * `from` for the target department only once it has an invoice of each of
     * `types`. Material is needed to reach Inspection, Labor to reach PTO.
     */
    public const INVOICE_GATES = [
        'Inspection' => ['from' => 'Installation', 'types' => ['material']],
        'PTO' => ['from' => 'Inspection', 'types' => ['labor']],
    ];

    /**
     * Labels of the invoice types ("Labor", "Material") this project has no
     * invoice for, out of `$types` (both by default). Deleted invoices do not
     * count (the model soft-deletes).
     *
     * @param  array<int, string>|null  $types
     * @return array<int, string>
     */
    public function missingInvoiceTypeLabels(?array $types = null): array
    {
        $wanted = $types === null
            ? ProjectInvoiceDetail::REQUIRED_TYPES
            : array_intersect_key(ProjectInvoiceDetail::REQUIRED_TYPES, array_flip($types));

        $present = $this->invoiceDetails()->pluck('invoice_type')->all();

        return array_values(array_diff_key($wanted, array_flip($present)));
    }

    public function serviceTickets()
    {
        return $this->hasMany(ServiceTicket::class, 'project_id', 'id');
    }

    public function siteSurvey()
    {
        return $this->hasOne(SiteSurvey::class, 'project_id', 'id');
    }

    /** The funding-side lane this project sits in. NULL until it is enrolled. */
    public function zone()
    {
        return $this->belongsTo(Zone::class, 'zone_id', 'id');
    }

    /**
     * The boards' "Hide New Construction" checkbox (client, 2026-12-14): leaves
     * out the projects flagged New Construction (projects.is_adu). A view
     * filter only - nothing else reads it.
     */
    public function scopeWithoutNewConstruction($query)
    {
        return $query->where('projects.is_adu', 0);
    }

    /** The Archived department, where a cancelled or finished project goes. */
    public const ARCHIVED_DEPARTMENT_ID = 9;

    /**
     * The Pre-Inspection lane of the PTO department (client, 2026-12-15): the
     * projects whose Solar Install Date has been entered and whose MSA request
     * (PTO's MSA Request Date + MSA Request Number) is not both filled yet. No
     * project sits in this lane: it is a list the PTO team works from, whatever
     * department the project is in - PTO or past it included.
     *
     * - Only projects stamped `pre_inspection_lane_at` (install date entered
     *   from 2026-12-15 on); older projects stay off it, by client decision.
     * - In-Progress and Hold projects show; a cancelled or archived one does not.
     *   The status is the project's LATEST task's, as everywhere else.
     */
    public function scopeInPreInspectionLane($query)
    {
        return $query
            ->whereNotNull('projects.pre_inspection_lane_at')
            ->whereNotNull('projects.solar_install_date')
            ->where(function ($q) {
                $q->whereNull('projects.msa_request_date')
                    ->orWhereNull('projects.msa_request_number')
                    ->orWhereRaw("TRIM(projects.msa_request_number) = ''");
            })
            ->where('projects.department_id', '!=', self::ARCHIVED_DEPARTMENT_ID)
            ->whereIn(
                \Illuminate\Support\Facades\DB::raw('(select latest_task.status from tasks as latest_task where latest_task.project_id = projects.id and latest_task.deleted_at is null order by latest_task.id desc limit 1)'),
                ['In-Progress', 'Hold']
            );
    }

    /** Whether this project is on the PTO department's Pre-Inspection lane now. */
    public function isInPreInspectionLane(): bool
    {
        return static::whereKey($this->id)->inPreInspectionLane()->exists();
    }

    /**
     * Whether the PTO tab of this project's page carries PTO's own form (the
     * MSA request) although the project is in another department: opened from
     * the Pre-Inspection lane card, or on that lane however it was opened.
     */
    public static function opensPtoFormFor(self $project, ?string $ghost): bool
    {
        if ((int) $project->department_id === 7) {
            return true;
        }

        return $ghost === 'ghost' || $project->isInPreInspectionLane();
    }

    /**
     * Puts a project on the Pre-Inspection lane the first time its Solar
     * Install Date is entered. A date that was already on file, a later edit of
     * it, or a re-entry after clearing it changes nothing - the stamp is set
     * once. Takes the date as it was before the save.
     */
    public function enterPreInspectionLaneOnInstall($previousInstallDate): void
    {
        if (! empty($previousInstallDate) || empty($this->solar_install_date) || $this->pre_inspection_lane_at) {
            return;
        }

        static::whereKey($this->id)->update(['pre_inspection_lane_at' => now()]);
        $this->pre_inspection_lane_at = now();
    }

    /** True when a board request asked to hide New Construction projects. */
    public static function hidesNewConstruction(?\Illuminate\Http\Request $request): bool
    {
        return (bool) $request?->boolean('hide_nc');
    }

    /**
     * Projects whose deal's finance option may be on the Zones board - every
     * project except one whose option has "Show in Zones" = No (Cash). A
     * project with no finance option stays on. A deleted (retired) option
     * still counts, as it does everywhere a customer carries one.
     */
    public function scopeShownInZones($query)
    {
        return $query->whereNotExists(function ($sub) {
            $sub->selectRaw('1')
                ->from('customer_finances')
                ->join('finance_options', 'finance_options.id', '=', 'customer_finances.finance_option_id')
                ->whereColumn('customer_finances.customer_id', 'projects.customer_id')
                ->whereNull('customer_finances.deleted_at')
                ->where('finance_options.show_in_zones', false);
        });
    }

    public function zoneDates()
    {
        return $this->hasMany(ProjectZoneDate::class);
    }

    public function zoneMovements()
    {
        return $this->hasMany(ProjectZoneMovement::class, 'project_id', 'id');
    }

    public function zoneNotes()
    {
        return $this->hasMany(ProjectZoneNote::class, 'project_id', 'id');
    }

    public function zoneFiles()
    {
        return $this->hasMany(ProjectZoneFile::class, 'project_id', 'id');
    }

    /**
     * Who holds the project on the funding side, and the note on its zone card.
     * Separate from the department task (`notes` / `assignedPerson`), which is
     * Operations' assignment and is never changed from the Zones side.
     */
    public function zoneAssignment()
    {
        return $this->hasOne(ProjectZoneAssignment::class)->latestOfMany();
    }
}
