<div class="card mt-4">
    <style>
        .account-transactions-table th,
        .account-transactions-table td {
            vertical-align: middle;
        }

        .account-transactions-table .transaction-actions {
            width: 150px;
            min-width: 150px;
        }

        .transaction-action-group {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            white-space: nowrap;
        }

        .transaction-action-btn {
            min-width: 34px;
            height: 34px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            border-radius: 8px !important;
            line-height: 1;
        }

        .transaction-delete-confirm {
            display: flex;
            align-items: center;
            gap: 0.4rem;
            margin-top: 0.55rem;
            white-space: nowrap;
            font-size: 0.78rem;
        }

        .account-amount-helper {
            display: block;
            margin-top: 0.3rem;
            font-size: 0.72rem;
            line-height: 1.25;
        }

        .account-transaction-action-col {
            align-self: end;
        }

        @media (max-width: 991.98px) {
            .account-transaction-action-col {
                align-self: start;
            }
        }
    </style>
    <div class="card-header">
        <h3 class=" fw-bold flex-fill mb-0 mt-sm-0" data-bs-toggle="collapse" aria-expanded="false"
            aria-controls="adderTable">Account Transactions</h3>
    </div>
    <div class="card-body">
        @if (session()->has('message'))
            <div class="alert alert-success">{{ session('message') }}</div>
        @endif
        @can('Account Transactions Edit')
            <form wire:submit.prevent="{{ $isEditMode ? 'update' : 'save' }}" class="mb-4">
                <div class="row g-3 align-items-start">
                    <div class="col-xl-3 col-lg-4 col-md-6">
                        <label class="form-label">Payee</label>
                        <select class="form-select form-control" aria-label="Default select Payee"
                            wire:model.defer="payee">
                            <option value="">Select Payee</option>
                            @foreach (\App\Models\AccountTransaction::payeeChoices($originalPayee) as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('payee')
                            <span class="text-danger">{{ $message }}</span>
                        @enderror
                    </div>
                    <div class="col-xl-3 col-lg-4 col-md-6">
                        <label class="form-label">Milestone</label>
                        <input type="text" class="form-control" wire:model.defer="milestone">
                        @error('milestone')
                            <span class="text-danger">{{ $message }}</span>
                        @enderror
                    </div>
                    <div class="col-xl-3 col-lg-4 col-md-6">
                        <label class="form-label">Amount</label>
                        <input type="number" step="0.01" class="form-control" wire:model.defer="amount"
                            placeholder="Positive or negative">
                        <small class="text-muted account-amount-helper">Use positive or negative values for debit/credit.</small>
                        @error('amount')
                            <span class="text-danger">{{ $message }}</span>
                        @enderror
                    </div>
                    <div class="col-xl-3 col-lg-4 col-md-6">
                        <label class="form-label">Deduction Amount</label>
                        <input type="number" step="0.01" class="form-control" wire:model.defer="deduction_amount">
                        @error('deduction_amount')
                            <span class="text-danger">{{ $message }}</span>
                        @enderror
                    </div>
                    <div class="col-xl-3 col-lg-4 col-md-6">
                        <label class="form-label">Transaction Date</label>
                        <input type="date" class="form-control" wire:model.defer="transaction_date">
                        @error('transaction_date')
                            <span class="text-danger">{{ $message }}</span>
                        @enderror
                    </div>
                    <div class="col-xl-4 col-lg-4 col-md-6">
                        <label class="form-label">Details</label>
                        <input type="text" class="form-control" wire:model.defer="transaction_details">
                        @error('transaction_details')
                            <span class="text-danger">{{ $message }}</span>
                        @enderror
                    </div>
                    <div class="col-xl-3 col-lg-4 col-md-6">
                        <label class="form-label">Status</label>
                        <select class="form-select form-control" aria-label="Default select Status"
                            wire:model.live="status">
                            <option value="Open">Open</option>
                            <option value="Closed">Closed</option>
                        </select>
                        @error('status')
                            <span class="text-danger">{{ $message }}</span>
                        @enderror
                    </div>
                    @if ($isEditMode && $paidSoFar > 0 && $originalStatus === 'Open')
                        <div class="col-12">
                            <small class="text-muted">Part paid: ${{ number_format($paidSoFar, 2) }} received / paid so far{{ $paymentCount > 1 ? ' in ' . $paymentCount . ' payments' : '' }}. Record the next payment from the Transaction Portal, or set Closed with the total received.</small>
                        </div>
                    @endif
                    @if ($status === 'Closed')
                        <div class="col-xl-3 col-lg-4 col-md-6">
                            <label class="form-label">Total Received / Paid</label>
                            <input type="number" step="0.01" min="0" class="form-control" wire:model.defer="settled_amount">
                            @error('settled_amount')
                                <span class="text-danger">{{ $message }}</span>
                            @enderror
                        </div>
                        <div class="col-xl-3 col-lg-4 col-md-6">
                            <label class="form-label">Received / Paid Date</label>
                            <input type="date" class="form-control" wire:model.defer="settled_date">
                            @error('settled_date')
                                <span class="text-danger">{{ $message }}</span>
                            @enderror
                        </div>
                    @endif
                    <div class="col-xl-2 col-lg-4 col-md-6 account-transaction-action-col">
                        <button type="submit" class="btn btn-primary w-100">
                            {{ $isEditMode ? 'Update' : 'Add' }}
                        </button>
                        @if ($isEditMode)
                            <button type="button" class="btn btn-secondary w-100 mt-1"
                                wire:click="resetForm">Cancel</button>
                        @endif
                    </div>
                </div>
            </form>
        @endcan
        <div class="table-responsive">
            @php
                $totalAmount = $transactions->sum('amount');
                $totalDeductionAmount = $transactions->sum('deduction_amount');
                $totalRemittedAmount = $transactions->sum(fn($transaction) => $transaction->remitted_amount);
            @endphp
            <table class="table table-bordered table-hover align-middle account-transactions-table">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>Payee</th>
                        <th>Milestone</th>
                        <th>Amount</th>
                        <th>Deduction Amount</th>
                        <th>Remitted Amount</th>
                        <th>Date</th>
                        <th>Email Trigger</th>
                        <th>Details</th>
                        <th>Status</th>
                        @can('Account Transactions Edit')
                            <th class="transaction-actions text-center">Actions</th>
                        @endcan
                    </tr>
                </thead>
                <tbody>
                    @forelse($transactions as $i => $transaction)
                        <tr>
                            <td>{{ $i + 1 }}</td>
                            <td>{{ $transaction->payee_label  }}</td>
                            <td>{{ $transaction->milestone }}</td>
                            <td>${{ number_format($transaction->amount, 2) }}</td>
                            <td>${{ number_format($transaction->deduction_amount, 2) }}</td>
                            <td>${{ number_format($transaction->remitted_amount , 2) }}</td>
                            <td>{{ date('d M Y',strtotime($transaction->transaction_date)) }}</td>
                            {{-- Finance milestones only: what makes it expected and when its email went. --}}
                            <td>
                                @if ($transaction->awaiting_email_trigger)
                                    <span class="badge bg-warning text-dark">Waiting</span>
                                    <small class="d-block text-muted mt-1">for {{ $transaction->email_trigger_label }}</small>
                                @elseif ($transaction->email_trigger_label)
                                    {{ $transaction->email_trigger_label }}
                                    @if ($transaction->email_trigger_date)
                                        <small class="d-block text-muted">{{ date('d M Y', strtotime($transaction->email_trigger_date)) }}</small>
                                    @endif
                                    @if ($transaction->email_sent_at)
                                        <small class="d-block text-muted">Email sent {{ $transaction->email_sent_at->format('d M Y') }}</small>
                                    @endif
                                @elseif ($transaction->email_sent_at)
                                    <small class="text-muted">Email sent {{ $transaction->email_sent_at->format('d M Y') }}</small>
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                            <td>{{ $transaction->transaction_details }}</td>
                            <td>
                                <span
                                    class="badge {{ $transaction->status === 'Open' ? 'bg-success' : 'bg-secondary' }}">{{ $transaction->status }}</span>
                                @if ($transaction->settled_date && $transaction->status === 'Open')
                                    <small class="d-block text-muted mt-1">Part paid: ${{ number_format($transaction->settled_amount, 2) }} so far, last on {{ date('d M Y', strtotime($transaction->settled_date)) }}</small>
                                @elseif ($transaction->settled_date)
                                    <small class="d-block text-muted mt-1">${{ number_format($transaction->settled_amount, 2) }} on {{ date('d M Y', strtotime($transaction->settled_date)) }}</small>
                                @endif
                            </td>
                            @can('Account Transactions Edit')
                                <td class="transaction-actions text-center">
                                    {{-- Logged from a material invoice payment: the invoice is its source, so it is changed there (Transaction Portal), not here. --}}
                                    @if ($transaction->isSupplierInvoicePayment())
                                        <small class="text-muted" title="Logged when the material invoice was paid in the Transaction Portal. Remove that payment or reopen the invoice there to undo it.">From material invoice</small>
                                    @else
                                    <div class="transaction-action-group">
                                        <button class="btn btn-sm btn-info transaction-action-btn" title="Edit"
                                            wire:click="edit({{ $transaction->id }})">
                                            <i class="icofont-edit"></i>
                                        </button>
                                        <button class="btn btn-sm btn-danger transaction-action-btn" title="Delete"
                                            wire:click="confirmDelete({{ $transaction->id }})">
                                            <i class="icofont-trash"></i>
                                        </button>
                                    </div>
                                    @if ($confirmingDeleteId === $transaction->id)
                                        <div class="transaction-delete-confirm">
                                            <span>Are you sure?</span>
                                            <button class="btn btn-sm btn-danger"
                                                wire:click="delete({{ $transaction->id }})">Yes</button>
                                            <button class="btn btn-sm btn-secondary"
                                                wire:click="$set('confirmingDeleteId', null)">No</button>
                                        </div>
                                    @endif
                                    @endif
                                </td>
                            @endcan
                        </tr>
                    @empty
                        <tr>
                            <td colspan="@can('Account Transactions Edit') 11 @else 10 @endcan" class="text-center">No transactions found.</td>
                        </tr>
                    @endforelse
                </tbody>
                <tfoot class="table-light">
                    <tr>
                        <th colspan="3" class="text-end">Totals</th>
                        <th>${{ number_format($totalAmount, 2) }}</th>
                        <th>${{ number_format($totalDeductionAmount, 2) }}</th>
                        <th>${{ number_format($totalRemittedAmount, 2) }}</th>
                        <th colspan="@can('Account Transactions Edit') 5 @else 4 @endcan"></th>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</div>
