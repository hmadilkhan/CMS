{{-- Guest links: a read-only link to this project for someone without a CRM user.
     Make, copy, email and revoke - see ProjectGuestLinkController / docs/guest-links.md. --}}
<div class="modal fade" id="guestLinksModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="icofont-share me-1"></i> Guest Links</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-3">
                    A guest link opens this project's notes, department details and files, read-only and without a login -
                    for an outside sub-contractor who has no CRM user. Prices, finance and the customer's phone and email are never shown.
                </p>

                @if (session('guest_link_notice'))
                    <div class="alert alert-{{ session('guest_link_notice')['type'] }} py-2">{{ session('guest_link_notice')['message'] }}</div>
                @endif

                <form method="POST" action="{{ route('projects.guest-links.store', $project) }}" class="border rounded p-3 mb-4">
                    @csrf
                    <div class="row g-2 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label small mb-1" for="guest_name">Guest name / company <span class="text-muted">(optional)</span></label>
                            <input type="text" class="form-control form-control-sm" id="guest_name" name="guest_name" maxlength="120" value="{{ old('guest_name') }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small mb-1" for="guest_expires_in">Link works for</label>
                            <select class="form-select form-select-sm" id="guest_expires_in" name="expires_in">
                                @foreach (\App\Services\ProjectGuestLinkService::EXPIRY_CHOICES as $days => $label)
                                    <option value="{{ $days }}" @selected((int) old('expires_in', \App\Services\ProjectGuestLinkService::DEFAULT_EXPIRY_DAYS) === $days)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small mb-1" for="guest_email">Email it to <span class="text-muted">(optional)</span></label>
                            <input type="email" class="form-control form-control-sm" id="guest_email" name="email" maxlength="190" value="{{ old('email') }}">
                        </div>
                        <div class="col-md-2 d-grid">
                            <button type="submit" class="btn btn-sm btn-primary">Create link</button>
                        </div>
                    </div>
                    @if ($errors->has('guest_name') || $errors->has('expires_in') || $errors->has('email'))
                        <div class="text-danger small mt-2">{{ $errors->first('guest_name') ?: ($errors->first('expires_in') ?: $errors->first('email')) }}</div>
                    @endif
                </form>

                @if ($guestLinks->isEmpty())
                    <p class="text-muted fst-italic mb-0">No guest links for this project yet.</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Guest</th>
                                    <th>Status</th>
                                    <th>Expires</th>
                                    <th>Opened</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($guestLinks as $guestLink)
                                    <tr @class(['table-warning' => session('guest_link_notice.link_id') == $guestLink->id, 'text-muted' => ! $guestLink->isUsable()])>
                                        <td>
                                            <div class="fw-semibold">{{ $guestLink->guest_name ?: 'Guest' }}</div>
                                            <div class="small text-muted">by {{ $guestLink->creator->name ?? 'someone' }}, {{ $guestLink->created_at->format('M j, Y') }}@if ($guestLink->last_sent_to) &middot; sent to {{ $guestLink->last_sent_to }}@endif</div>
                                        </td>
                                        <td>
                                            <span @class(['badge', 'bg-success' => $guestLink->isUsable(), 'bg-secondary' => ! $guestLink->isUsable()])>{{ $guestLink->statusLabel() }}</span>
                                        </td>
                                        <td class="small">{{ $guestLink->expires_at ? $guestLink->expires_at->format('M j, Y') : 'Never' }}</td>
                                        <td class="small">
                                            {{ $guestLink->open_count }}x
                                            @if ($guestLink->last_opened_at)
                                                <div class="text-muted">last {{ $guestLink->last_opened_at->format('M j, g:i A') }}</div>
                                            @endif
                                        </td>
                                        <td class="text-end">
                                            @if ($guestLink->isUsable())
                                                <div class="input-group input-group-sm mb-1 justify-content-end flex-nowrap">
                                                    <input type="text" class="form-control form-control-sm guest-link-url" readonly value="{{ app(\App\Services\ProjectGuestLinkService::class)->url($guestLink) }}" style="min-width: 140px;">
                                                    <button type="button" class="btn btn-outline-secondary guest-link-copy" title="Copy link"><i class="icofont-ui-copy"></i></button>
                                                </div>
                                                <form method="POST" action="{{ route('projects.guest-links.send', $guestLink) }}" class="input-group input-group-sm mb-1 flex-nowrap">
                                                    @csrf
                                                    <input type="email" name="email" class="form-control form-control-sm" placeholder="email" required maxlength="190" style="min-width: 140px;">
                                                    <button type="submit" class="btn btn-outline-primary" title="Email link"><i class="icofont-email"></i></button>
                                                </form>
                                                <form method="POST" action="{{ route('projects.guest-links.revoke', $guestLink) }}" onsubmit="return confirm('Revoke this guest link? It will stop working straight away.');">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="icofont-close-circled"></i> Revoke</button>
                                                </form>
                                            @else
                                                <span class="small text-muted">-</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('#guestLinksModal .guest-link-copy').forEach(function (button) {
            button.addEventListener('click', function () {
                var input = button.parentElement.querySelector('.guest-link-url');
                var done = function () {
                    button.innerHTML = '<i class="icofont-check"></i>';
                    setTimeout(function () { button.innerHTML = '<i class="icofont-ui-copy"></i>'; }, 1500);
                };
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(input.value).then(done);
                } else {
                    input.select();
                    document.execCommand('copy');
                    done();
                }
            });
        });

        {{-- Back from creating, sending or revoking: open the window again. --}}
        @if (session('guest_link_notice') || $errors->has('guest_name') || $errors->has('expires_in') || $errors->has('email'))
            var modal = document.getElementById('guestLinksModal');
            if (modal && window.bootstrap) {
                window.bootstrap.Modal.getOrCreateInstance(modal).show();
            }
        @endif
    });
</script>
