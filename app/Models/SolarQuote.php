<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A quote from the public Solar Quote tool - see docs/solar-quote.md.
 */
class SolarQuote extends Model
{
    use SoftDeletes;

    public const STATUS_STARTED = 'started';

    public const STATUS_SUBMITTED = 'submitted';

    /** Status => label, in the order the sales team works them. */
    public const STATUSES = [
        'started' => 'Started (not submitted)',
        'submitted' => 'Submitted',
        'contacted' => 'Contacted',
        'converted' => 'Converted',
        'closed' => 'Closed',
    ];

    protected $guarded = [];

    protected $hidden = ['token'];

    protected $casts = [
        'roof_polygons' => 'array',
        'estimate' => 'array',
        'submitted_at' => 'datetime',
        'lat' => 'float',
        'lng' => 'float',
    ];

    protected static function booted(): void
    {
        static::creating(function (SolarQuote $quote) {
            $quote->token ??= (string) Str::uuid();
            $quote->reference ??= self::newReference();
        });
    }

    /** "SQ-" + 6 unambiguous characters, unique. */
    public static function newReference(): string
    {
        do {
            $reference = 'SQ-'.strtoupper(Str::of(Str::random(12))->replaceMatches('/[^A-HJ-NP-Z2-9]/i', '')->substr(0, 6));
        } while (strlen($reference) < 9 || self::withTrashed()->where('reference', $reference)->exists());

        return $reference;
    }

    public function utilityCompany(): BelongsTo
    {
        return $this->belongsTo(UtilityCompany::class)->withTrashed();
    }

    /** Bills the visitor uploaded on the way to this quote. */
    public function bills(): HasMany
    {
        return $this->hasMany(SolarQuoteBill::class)->latest('id');
    }

    public function getFullNameAttribute(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }
}
