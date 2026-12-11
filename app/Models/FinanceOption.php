<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class FinanceOption extends Model
{
    use HasFactory,SoftDeletes;

    protected $guarded = [];

    /**
     * Does this finance option split the contract into a third-party credit and
     * a customer portion?
     *
     * Set per option by the "TPO Credit Split" dropdown in Operations → Finance
     * Options (`uses_tpo_split`). An option that does collects Solar + Battery
     * TPO Credit on the customer form and shows the pair on the project's
     * Financial Ledger. Prepaid PPA and Wheelhouse Credit Union were switched
     * on by the migration that added the column.
     */
    public function usesCustomerPortion(): bool
    {
        return (bool) $this->uses_tpo_split;
    }

    /** "Dealer Fee Base" choices in Operations → Finance Options. */
    public const DEALER_FEE_BASES = [
        'contract_amount' => 'Contract Amount',
        'customer_portion' => 'Customer Portion',
    ];

    /**
     * Is the dealer fee charged on the Customer Portion rather than the whole
     * contract? Set per option ("Dealer Fee Base"); Wheelhouse Credit Union
     * was the one that did when it was hard-coded. Only meaningful while the
     * option splits the contract - without TPO credits there is no Customer
     * Portion (it is stored as 0), so the fee falls back to the contract.
     */
    public function chargesDealerFeeOnCustomerPortion(): bool
    {
        return $this->usesCustomerPortion() && $this->dealer_fee_base === 'customer_portion';
    }

    /**
     * Do this option's projects belong on the Zones board? Set per option by
     * the "Show in Zones" dropdown in Operations → Finance Options
     * (`show_in_zones`). Cash was switched off by the migration that added it:
     * no lender, nothing for the funding side to do. Project::scopeShownInZones()
     * is what the board and the zone entry read.
     */
    public function showsInZones(): bool
    {
        return (bool) ($this->show_in_zones ?? true);
    }

    public function milestones()
    {
        return $this->hasMany(FinanceOptionMilestone::class)->orderBy('sort_order');
    }

    /*
     * A deleted finance option is retired, not erased: the customers who
     * already carry it keep it (their projects, ledger and milestones read it
     * through CustomerFinance::finance(), which includes deleted ones), but no
     * new customer may be given it. These three say which options a screen
     * may offer.
     */

    /**
     * The options a customer form may offer: the live ones, plus the deleted
     * one the customer already carries, so editing an old customer neither
     * loses nor silently swaps its option.
     */
    public function scopeSelectableFor($query, $currentId = null)
    {
        return $query->withTrashed()->where(function ($query) use ($currentId) {
            $query->whereNull('finance_options.deleted_at');

            if (! empty($currentId)) {
                $query->orWhere('finance_options.id', $currentId);
            }
        });
    }

    /**
     * Filter lists (board, reports, Transaction Portal): the live options, plus
     * every deleted one a customer still carries, so old projects stay findable.
     */
    public function scopeActiveOrInUse($query)
    {
        return $query->withTrashed()->where(function ($query) {
            $query->whereNull('finance_options.deleted_at')
                ->orWhereIn('finance_options.id', CustomerFinance::query()
                    ->whereNotNull('finance_option_id')
                    ->select('finance_option_id'));
        });
    }

    /**
     * Validation rule for a posted finance_option_id: a live option, or the
     * deleted one the record already carries ($currentId).
     */
    public static function selectableRule($currentId = null): \Closure
    {
        return function ($attribute, $value, $fail) use ($currentId) {
            if (static::selectableFor($currentId)->whereKey($value)->exists()) {
                return;
            }

            $fail(static::onlyTrashed()->whereKey($value)->exists()
                ? 'This finance option has been deleted and can no longer be selected.'
                : 'The selected finance option is invalid.');
        };
    }
}
