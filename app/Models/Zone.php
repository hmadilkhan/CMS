<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A funding-side lane: Pre NTP, NTP, M1, M2, Archived.
 *
 * The five rows are seeded by migration and are not managed from the UI - the
 * module's whole flow (auto entry, auto promotion, the hidden archive) is keyed
 * off their slugs.
 */
class Zone extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'show_in_list' => 'boolean',
        'has_approval_date' => 'boolean',
        'has_submittal_date' => 'boolean',
    ];

    public function projects()
    {
        return $this->hasMany(Project::class);
    }

    /** The lanes the Zones board draws, in pipeline order. Archived is not one. */
    public function scopeOnBoard($query)
    {
        return $query->where('show_in_list', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('order');
    }

    public function isArchive(): bool
    {
        return $this->slug === config('zones.archived_zone', 'archived');
    }

    /**
     * Does this zone keep an approval date ("M1 Approval Date")? Turning the flag
     * on is all a new zone needs for the date field and its finance-milestone
     * trigger to appear. WHICH tab collects it is config
     * (`zones.approval_date_tab`): M1's is filed from the M2 tab.
     */
    public function collectsApprovalDate(): bool
    {
        return $this->has_approval_date && ! $this->isArchive();
    }

    public function approvalDateLabel(): string
    {
        return $this->name.' Approval Date';
    }

    /**
     * Does this zone's own tab collect the date its paperwork was submitted
     * ("NTP Submittal Date")? A record only - no milestone fires on it.
     */
    public function collectsSubmittalDate(): bool
    {
        return $this->has_submittal_date && ! $this->isArchive();
    }

    public function submittalDateLabel(): string
    {
        return $this->name.' Submittal Date';
    }
}
