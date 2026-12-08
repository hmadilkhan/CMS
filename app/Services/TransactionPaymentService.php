<?php

namespace App\Services;

use App\Models\AccountTransaction;
use App\Models\ProjectInvoiceDetail;
use App\Models\TransactionPayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Part payments: money received or paid against an account transaction or a
 * material invoice, one row per payment (transaction_payments).
 *
 * The parent keeps the summary every other screen already reads:
 *   settled_amount  the total received / paid so far (null when nothing yet)
 *   settled_date    the day of the last payment
 *   status          Closed once the total reaches the amount, or when a
 *                   payment is recorded as the last one (closed short);
 *                   Open otherwise, so a part-paid row stays on the board
 *                   with its balance.
 *
 * A row closed before payments were recorded one by one has a settled_amount
 * but no payment rows; it is shown from those two columns (see history()).
 *
 * Batches: a payable in a batch (`pay_run_date`) may have only part of its
 * balance planned for it (`pay_run_amount`, null = the whole balance). A
 * payment made while the row is in a batch is that batch's payment: it keeps
 * the batch day (`transaction_payments.pay_run_date`), so a payable paid
 * across two batches shows under both. A row the payment leaves open drops
 * out of the batch - the rest goes in a later batch when Finance puts it
 * there. A row it closes keeps its batch day, as before.
 */
class TransactionPaymentService
{
    /** Cent tolerance: a row paid to within half a cent of its amount is paid in full. */
    private const EPSILON = 0.005;

    /** What the row is for in full: a payment less its deduction, or a payable's amount. */
    public function fullAmount(AccountTransaction|ProjectInvoiceDetail $record): float
    {
        if ($record instanceof AccountTransaction && (float) $record->amount > 0) {
            return round((float) $record->amount - (float) $record->deduction_amount, 2);
        }

        return round(abs((float) $record->amount), 2);
    }

    /** Received / paid so far. */
    public function paid(AccountTransaction|ProjectInvoiceDetail $record): float
    {
        return round((float) $record->settled_amount, 2);
    }

    /** Still to come. Never below zero. */
    public function balance(AccountTransaction|ProjectInvoiceDetail $record): float
    {
        return max(0.0, round($this->fullAmount($record) - $this->paid($record), 2));
    }

    /**
     * What the batch the row is in is to pay: its planned part, never more
     * than the balance, or the whole balance. Null = not in a batch.
     */
    public function batchAmount(AccountTransaction|ProjectInvoiceDetail $record): ?float
    {
        if (! $record->pay_run_date || $record->status !== AccountTransaction::STATUS_OPEN) {
            return null;
        }

        $balance = $this->balance($record);

        return $record->pay_run_amount !== null
            ? min(round((float) $record->pay_run_amount, 2), $balance)
            : $balance;
    }

    /**
     * Record money received / paid. The row closes when it is now paid in
     * full, or when `$final` (the rest is not coming); otherwise it stays Open
     * with the balance. Made while the row is in a batch, it is that batch's
     * payment (see the class comment).
     */
    public function record(AccountTransaction|ProjectInvoiceDetail $record, float $amount, string $date, bool $final = false): TransactionPayment
    {
        $amount = round(abs($amount), 2);
        $date = Carbon::parse($date)->toDateString();

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount received or paid.']);
        }

        return DB::transaction(function () use ($record, $amount, $date, $final) {
            $this->keepLegacySettlement($record);

            $batch = $record->status === AccountTransaction::STATUS_OPEN && $record->pay_run_date
                ? Carbon::parse($record->pay_run_date)->toDateString()
                : null;

            $payment = $record->payments()->create([
                'amount' => $amount,
                'paid_on' => $date,
                'pay_run_date' => $batch,
                'created_by' => auth()->id(),
            ]);

            $this->sync($record, $final ? true : null);
            $this->logSupplierPayment($record, $payment);

            if ($batch) {
                // Its batch is paid: still open, the rest waits for a later
                // batch; closed, it keeps the day it was paid under.
                $record->forceFill($record->status === AccountTransaction::STATUS_OPEN
                    ? ['pay_run_date' => null, 'pay_run_amount' => null]
                    : ['pay_run_amount' => null])->save();
            }

            $this->log($record, 'payment', [
                'payment_id' => $payment->id,
                'amount' => $amount,
                'paid_on' => $date,
                'batch' => $batch,
                'paid_so_far' => $this->paid($record),
                'balance' => $this->balance($record),
                'status' => $record->status,
            ], ($record->status === AccountTransaction::STATUS_CLOSED ? 'recorded the last payment of ' : 'recorded a part payment of ')
                .$this->money($amount).' on '.Carbon::parse($date)->format('m/d/Y')
                .($batch ? ' in the '.Carbon::parse($batch)->format('m/d/Y').' batch' : '')
                .' ('.$this->money($this->paid($record)).' of '.$this->money($this->fullAmount($record)).' paid)');

            return $payment;
        });
    }

    /** Close a row with nothing more to record (it was already paid, or is written off). */
    public function close(AccountTransaction|ProjectInvoiceDetail $record): void
    {
        $this->sync($record, true);
    }

    /**
     * Undo one payment. The row reopens unless what is left still pays it in
     * full. A payment made in a batch puts the row back in that batch for
     * that amount, unless the row has since gone into another batch.
     */
    public function remove(TransactionPayment $payment): void
    {
        $record = $payment->parent();

        DB::transaction(function () use ($payment, $record) {
            $payment->delete();
            $this->unlogSupplierPayments([$payment->id]);

            if (! $record) {
                return;
            }

            $this->sync($record);
            $this->restoreBatch($record, $payment);

            $this->log($record, 'payment removed', [
                'payment_id' => $payment->id,
                'amount' => (float) $payment->amount,
                'paid_on' => $payment->paid_on?->toDateString(),
                'paid_so_far' => $this->paid($record),
                'status' => $record->status,
            ], 'removed the payment of '.$this->money((float) $payment->amount).' made on '.$payment->paid_on?->format('m/d/Y'));
        });
    }

    /**
     * Undo every payment: the row is Open with nothing received / paid
     * (Reopen). A row closed in a batch is back in it for its whole balance.
     */
    public function removeAll(AccountTransaction|ProjectInvoiceDetail $record): void
    {
        DB::transaction(function () use ($record) {
            $payments = $record->payments()->get();
            $payments->each->delete();
            $this->unlogSupplierPayments($payments->pluck('id')->all());
            $this->sync($record, false);

            if ($record->pay_run_amount !== null) {
                $record->forceFill(['pay_run_amount' => null])->save();
            }
        });
    }

    /**
     * A removed batch payment puts its row back in that batch for the amount
     * it paid (the whole balance when that covers it) - unless the row is
     * closed, or has since gone into a different batch.
     */
    private function restoreBatch(AccountTransaction|ProjectInvoiceDetail $record, TransactionPayment $payment): void
    {
        if (! $payment->pay_run_date || $record->status !== AccountTransaction::STATUS_OPEN) {
            return;
        }

        $batch = $payment->pay_run_date->toDateString();

        if ($record->pay_run_date && Carbon::parse($record->pay_run_date)->toDateString() !== $batch) {
            return;
        }

        $amount = round((float) $payment->amount, 2);

        $record->forceFill([
            'pay_run_date' => $batch,
            'pay_run_amount' => $amount < $this->balance($record) - self::EPSILON ? $amount : null,
        ])->save();
    }

    /**
     * A material invoice paid (in full or in part) is also logged in Account
     * Transactions as a payment to the Supplier - one row per payment, Closed,
     * linked to the invoice and to the payment. The Transaction Portal does
     * not list these rows (the invoice is already in its Material lane), so the
     * money is never counted twice; they show on the project's Account
     * Transactions and in the Transaction Report.
     */
    private function logSupplierPayment(AccountTransaction|ProjectInvoiceDetail $record, TransactionPayment $payment): void
    {
        if (! $record instanceof ProjectInvoiceDetail || $record->invoice_type !== 'material') {
            return;
        }

        $items = [
            'project_id' => $record->project_id,
            'project_invoice_detail_id' => $record->id,
            'transaction_payment_id' => $payment->id,
            'payee' => 'supplier',
            'milestone' => 'Material Invoice',
            'amount' => -round((float) $payment->amount, 2),
            'deduction_amount' => 0,
            'transaction_date' => $payment->paid_on->toDateString(),
            'transaction_details' => 'Material invoice paid'.($record->original_file_name ? ' - '.$record->original_file_name : ''),
            'status' => AccountTransaction::STATUS_CLOSED,
            'settled_amount' => round((float) $payment->amount, 2),
            'settled_date' => $payment->paid_on->toDateString(),
        ];

        $transaction = AccountTransaction::create($items);
        $user = auth()->user();

        $activity = activity('AccountTransaction')
            ->performedOn($transaction)
            ->withProperties($items)
            ->setEvent('created');

        if ($user) {
            $activity->causedBy($user);
        }

        $activity->log(($user?->name ?? 'System').' created the account transaction for the material invoice paid: Supplier payment.');
    }

    /** The Supplier rows of invoice payments that were removed go with them (soft delete, logged). */
    private function unlogSupplierPayments(array $paymentIds): void
    {
        if (! $paymentIds) {
            return;
        }

        $user = auth()->user();

        AccountTransaction::whereIn('transaction_payment_id', $paymentIds)->get()->each(function (AccountTransaction $transaction) use ($user) {
            $transaction->delete();

            $activity = activity('AccountTransaction')
                ->performedOn($transaction)
                ->withProperties($transaction->only(['project_id', 'project_invoice_detail_id', 'transaction_payment_id', 'amount', 'transaction_date']))
                ->setEvent('deleted');

            if ($user) {
                $activity->causedBy($user);
            }

            $activity->log(($user?->name ?? 'System').' deleted the account transaction for the material invoice payment removed: Supplier payment.');
        });
    }

    /**
     * Make what a closed row received / paid add up to `$total`, the last
     * payment on `$date` (the Account Transactions form edits the total, not
     * the payments one by one). Its last payment takes the difference; a row
     * with no payment rows gets one for the whole total.
     */
    public function setTotal(AccountTransaction|ProjectInvoiceDetail $record, float $total, string $date): void
    {
        $total = round(abs($total), 2);
        $date = Carbon::parse($date)->toDateString();

        DB::transaction(function () use ($record, $total, $date) {
            $payments = $record->payments()->get();

            if ($payments->isEmpty()) {
                if ($total > 0) {
                    // Closed from the Account Transactions form while in a batch: paid in that batch.
                    $batch = $record->status === AccountTransaction::STATUS_OPEN && $record->pay_run_date
                        ? Carbon::parse($record->pay_run_date)->toDateString()
                        : null;

                    $record->payments()->create(['amount' => $total, 'paid_on' => $date, 'pay_run_date' => $batch, 'created_by' => auth()->id()]);
                }
            } else {
                $last = $payments->last();
                $lastAmount = round($total - ((float) $payments->sum('amount') - (float) $last->amount), 2);

                if ($lastAmount <= 0) {
                    throw ValidationException::withMessages([
                        'settled_amount' => 'This was paid in '.$payments->count().' payments; the total cannot be less than the earlier ones ('
                            .$this->money((float) $payments->sum('amount') - (float) $last->amount).'). Change them from the Transaction Portal.',
                    ]);
                }

                $last->update(['amount' => $lastAmount, 'paid_on' => $date]);
            }

            $this->sync($record, true);
        });
    }

    /**
     * Every payment, oldest first, as the board shows it, with the batch it
     * went out in (`batch`, null = none). A row closed before payments were
     * recorded one by one shows its one settled amount (it has no id, so it
     * cannot be removed on its own - Reopen does that).
     */
    public function history(AccountTransaction|ProjectInvoiceDetail $record): array
    {
        $payments = $record->relationLoaded('payments') ? $record->payments : $record->payments()->with('creator:id,name')->get();

        if ($payments->isEmpty()) {
            return $record->settled_date && (float) $record->settled_amount > 0
                ? [['id' => null, 'amount' => round((float) $record->settled_amount, 2), 'date' => Carbon::parse($record->settled_date)->toDateString(), 'batch' => null, 'by' => null]]
                : [];
        }

        return $payments->map(fn ($p) => [
            'id' => $p->id,
            'amount' => round((float) $p->amount, 2),
            'date' => $p->paid_on?->toDateString(),
            'batch' => $p->pay_run_date?->toDateString(),
            'by' => $p->creator?->name,
        ])->values()->all();
    }

    /**
     * Bring the parent in step with its payments. `$closed` null = closed when
     * paid in full; true / false = as given (closed short, or reopened).
     */
    public function sync(AccountTransaction|ProjectInvoiceDetail $record, ?bool $closed = null): void
    {
        $payments = $record->payments()->get(['amount', 'paid_on']);
        $paid = round((float) $payments->sum('amount'), 2);

        if ($closed === null) {
            $closed = $payments->isNotEmpty() && $paid >= $this->fullAmount($record) - self::EPSILON;
        }

        $record->forceFill([
            'status' => $closed ? AccountTransaction::STATUS_CLOSED : AccountTransaction::STATUS_OPEN,
            'settled_amount' => $payments->isEmpty() ? null : $paid,
            'settled_date' => $payments->isEmpty() ? null : $payments->max(fn ($p) => $p->paid_on->toDateString()),
        ])->save();

        $record->unsetRelation('payments');
    }

    /**
     * A row closed before payments were recorded one by one has its money in
     * settled_amount only. Before a first payment row is added, turn that into
     * a payment so the total keeps it.
     */
    private function keepLegacySettlement(AccountTransaction|ProjectInvoiceDetail $record): void
    {
        if ((float) $record->settled_amount > 0 && $record->settled_date && ! $record->payments()->exists()) {
            $record->payments()->create([
                'amount' => round((float) $record->settled_amount, 2),
                'paid_on' => Carbon::parse($record->settled_date)->toDateString(),
            ]);
        }
    }

    private function money(float $amount): string
    {
        return '$'.number_format($amount, 2);
    }

    private function log(AccountTransaction|ProjectInvoiceDetail $record, string $event, array $properties, string $what): void
    {
        $user = auth()->user();
        $logName = $record instanceof ProjectInvoiceDetail ? 'ProjectInvoiceDetail' : 'AccountTransaction';
        $subject = $record instanceof ProjectInvoiceDetail ? 'material invoice' : 'account transaction';

        $activity = activity($logName)
            ->performedOn($record)
            ->withProperties($properties)
            ->setEvent($event);

        if ($user) {
            $activity->causedBy($user);
        }

        $activity->log(($user?->name ?? 'System')." {$what} on the {$subject}.");
    }
}
