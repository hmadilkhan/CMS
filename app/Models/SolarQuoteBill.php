<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An electricity bill uploaded on the public Solar Quote page and what Claude
 * read from it - see docs/solar-quote.md, "Upload your bill". The file is on
 * the private `local` disk; only the CRM serves it, behind its permission.
 */
class SolarQuoteBill extends Model
{
    public const STATUS_READ = 'read';

    public const STATUS_FAILED = 'failed';

    public const DISK = 'local';

    protected $guarded = [];

    protected $hidden = ['token'];

    protected $casts = [
        'data' => 'array',
        'summary' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (SolarQuoteBill $bill) {
            $bill->token ??= (string) Str::uuid();
        });
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(SolarQuote::class, 'solar_quote_id');
    }

    /** A readable bill the quote can be sized from, by the token the browser holds. */
    public static function usableByToken(?string $token): ?self
    {
        if (! filled($token) || ! Str::isUuid($token)) {
            return null;
        }

        $bill = self::query()->where('token', $token)->where('status', self::STATUS_READ)->first();

        return ($bill?->summary['usable'] ?? false) ? $bill : null;
    }
}
