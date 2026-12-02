@extends('layouts.app')

@section('title', 'Account Settings')

@php
    $codesLeft = $user->recoveryCodesLeft();
    $codesMade = $user->recovery_codes_generated_at !== null;
    $codeTotal = \App\Models\User::RECOVERY_CODE_COUNT;
    $codeTone = ! $codesMade ? 'secondary' : ($codesLeft === 0 ? 'danger' : ($codesLeft <= 2 ? 'warning' : 'success'));
    $codePercent = $codesMade ? (int) round($codesLeft / max($codeTotal, 1) * 100) : 0;
@endphp

@push('styles')
    <style>
        /* ---- Who is signed in: the avatar and name, then the facts. */
        .settings-hero__identity {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 1rem 1.25rem;
            margin-block-end: 1.5rem;
        }
        .settings-hero__avatar {
            display: grid;
            place-items: center;
            flex-shrink: 0;
            inline-size: 4.5rem;
            block-size: 4.5rem;
            border-radius: 50%;
            background: linear-gradient(145deg, #e8eeff, #c9d7ff);
            color: #1a3466;
            font-size: 1.5rem;
            font-weight: 600;
        }
        .settings-hero__name { min-inline-size: 0; }

        .settings-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr)); gap: .75rem; }
        .settings-stat {
            display: flex;
            align-items: center;
            gap: .85rem;
            padding: .85rem 1rem;
            border: 1px solid var(--bs-border-color);
            border-radius: .75rem;
        }
        .settings-stat__label {
            font-size: .6875rem;
            font-weight: 600;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: var(--bs-secondary-color);
        }
        .settings-stat__value { font-weight: 600; color: var(--bs-heading-color); }

        /* ---- Each section: an icon tile beside its title. */
        .settings-icon {
            display: grid;
            place-items: center;
            flex-shrink: 0;
            inline-size: 2.5rem;
            block-size: 2.5rem;
            border-radius: .625rem;
        }
        .settings-icon i { font-size: 1.25rem; }
        .settings-section > .card-header { display: flex; align-items: flex-start; gap: .85rem; }
        .settings-section > .card-header .card-title { margin-block-end: .125rem; }

        .details-view { display: grid; grid-template-columns: auto 1fr; margin: 0; }
        .details-view dt,
        .details-view dd { padding-block: .75rem; border-block-end: 1px solid var(--bs-border-color); }
        .details-view dt { font-weight: 500; color: var(--bs-secondary-color); padding-inline-end: 1.5rem; }
        .details-view dd { margin: 0; min-inline-size: 0; overflow-wrap: anywhere; font-weight: 500; color: var(--bs-heading-color); }
        .details-view dt:first-of-type,
        .details-view dd:first-of-type { padding-block-start: 0; }

        /* ---- Two-factor status and the recovery code meter. */
        .settings-status {
            display: flex;
            align-items: center;
            gap: .85rem;
            padding: .85rem 1rem;
            border-radius: .75rem;
            background: var(--bs-success-bg-subtle);
            border: 1px solid var(--bs-success-border-subtle);
        }
        .settings-meter { block-size: .5rem; border-radius: 1rem; }

        .settings-action { padding-block-start: 1.25rem; margin-block-start: auto; border-block-start: 1px dashed var(--bs-border-color); }
        /* Both cards' buttons the same width, so the two forms line up. */
        .settings-action__button { flex: 0 0 13rem; }
        @media (max-width: 575.98px) { .settings-action__button { flex-basis: 100%; } }

        .recovery-codes { display: grid; grid-template-columns: repeat(auto-fill, minmax(10.5rem, 1fr)); gap: .5rem; }
        .recovery-codes li {
            border: 1px dashed var(--bs-border-color); border-radius: .5rem; padding: .5rem 0;
            text-align: center; font-family: var(--bs-font-monospace); font-size: 1.125rem; letter-spacing: .08em;
            background: var(--bs-tertiary-bg, transparent);
        }
    </style>
@endpush

@section('content')
    <x-page-header title="Account Settings" subtitle="Your name, username, password, authenticator app and recovery codes." />

    {{-- Without recovery codes, a lost or mismatched phone leaves no way in except the command line. --}}
    @if ($user->hasTwoFactor() && $codesLeft === 0 && ! session('recovery_codes'))
        <div class="alert alert-warning d-flex align-items-start gap-2 mb-4" role="alert">
            <i class="icon-base bx bx-error mt-1" aria-hidden="true"></i>
            <span><strong>You have no recovery codes.</strong> If your phone is lost or its codes stop working, they are the
                way back in. <a href="#recoveryCodesCard" class="alert-link">Make them now</a>.</span>
        </div>
    @endif

    {{-- Who is signed in, at a glance. --}}
    <div class="card settings-hero mb-4">
        <div class="card-body">
            <div class="settings-hero__identity">
                <div class="settings-hero__avatar" aria-hidden="true">{{ $user->initials() }}</div>
                <div class="settings-hero__name">
                    <h4 class="mb-0 text-truncate">{{ $user->name }}</h4>
                </div>
            </div>

            <div class="settings-stats">
                <div class="settings-stat">
                    <span class="settings-icon bg-label-primary"><i class="icon-base bx bx-log-in" aria-hidden="true"></i></span>
                    <div class="min-w-0">
                        <div class="settings-stat__label">Last sign-in</div>
                        <div class="settings-stat__value text-truncate">{{ $user->last_login_at?->diffForHumans() ?? '—' }}</div>
                    </div>
                </div>
                <div class="settings-stat">
                    <span class="settings-icon bg-label-info"><i class="icon-base bx bx-lock-alt" aria-hidden="true"></i></span>
                    <div class="min-w-0">
                        <div class="settings-stat__label">Password changed</div>
                        <div class="settings-stat__value text-truncate">{{ $user->password_changed_at?->diffForHumans() ?? 'never' }}</div>
                    </div>
                </div>
                <div class="settings-stat">
                    <span class="settings-icon bg-label-{{ $codeTone }}"><i class="icon-base bx bx-key" aria-hidden="true"></i></span>
                    <div class="min-w-0">
                        <div class="settings-stat__label">Recovery codes</div>
                        <div class="settings-stat__value text-truncate">{{ $codesMade ? "{$codesLeft} of {$codeTotal} left" : 'None yet' }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4 mb-4">
        <div class="col-lg-5">
            <div class="card settings-section h-100">
                <div class="card-header">
                    <span class="settings-icon bg-label-primary"><i class="icon-base bx bx-user" aria-hidden="true"></i></span>
                    <div>
                        <h5 class="card-title">Your details</h5>
                        <small class="text-muted">The name shown in CRMS and the username you sign in with.</small>
                    </div>
                </div>
                <div class="card-body">
                    {{-- Shown only: name and username cannot be edited here. --}}
                    <dl class="details-view">
                        <dt>Name</dt>
                        <dd>{{ $user->name }}</dd>
                        <dt>Username</dt>
                        <dd>{{ $user->username }}</dd>
                    </dl>
                    <div class="d-flex align-items-start gap-2 form-text mt-3">
                        <i class="icon-base bx bx-info-circle icon-sm mt-1" aria-hidden="true"></i>
                        <span>You sign in with this username. Letter case does not matter.</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-7">
            <div class="card settings-section h-100">
                <div class="card-header">
                    <span class="settings-icon bg-label-info"><i class="icon-base bx bx-lock-alt" aria-hidden="true"></i></span>
                    <div>
                        <h5 class="card-title">Change password</h5>
                        <small class="text-muted">Use one you do not use anywhere else.</small>
                    </div>
                </div>
                <div class="card-body">
                    <form method="POST" action="{{ route('settings.password.update') }}" class="d-flex flex-column h-100">
                        @csrf
                        @method('PUT')

                        <div class="mb-3 form-password-toggle">
                            <label for="current_password" class="form-label">Current password</label>
                            <div class="input-group input-group-merge @error('current_password') is-invalid @enderror">
                                <input type="password"
                                       id="current_password"
                                       name="current_password"
                                       class="form-control @error('current_password') is-invalid @enderror"
                                       required
                                       autocomplete="current-password">
                                <span class="input-group-text cursor-pointer" title="Show or hide">
                                    <i class="icon-base bx bx-hide" aria-hidden="true"></i>
                                </span>
                            </div>
                            @error('current_password')
                                <div class="invalid-feedback d-block">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="row g-3 mb-4">
                            <div class="col-sm-6 form-password-toggle">
                                <label for="password" class="form-label">New password</label>
                                <div class="input-group input-group-merge @error('password') is-invalid @enderror">
                                    <input type="password"
                                           id="password"
                                           name="password"
                                           class="form-control @error('password') is-invalid @enderror"
                                           required
                                           autocomplete="new-password">
                                    <span class="input-group-text cursor-pointer" title="Show or hide">
                                        <i class="icon-base bx bx-hide" aria-hidden="true"></i>
                                    </span>
                                </div>
                                @error('password')
                                    <div class="invalid-feedback d-block">{{ $message }}</div>
                                @enderror
                            </div>
                            <div class="col-sm-6 form-password-toggle">
                                <label for="password_confirmation" class="form-label">Confirm new password</label>
                                <div class="input-group input-group-merge">
                                    <input type="password"
                                           id="password_confirmation"
                                           name="password_confirmation"
                                           class="form-control"
                                           required
                                           autocomplete="new-password">
                                    <span class="input-group-text cursor-pointer" title="Show or hide">
                                        <i class="icon-base bx bx-hide" aria-hidden="true"></i>
                                    </span>
                                </div>
                            </div>
                            <div class="col-12 form-text mt-1">At least 8 characters, including a letter and a number.</div>
                        </div>

                        <div class="mt-auto">
                            <button type="submit" class="btn btn-primary">Update Password</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-xl-6">
            <div class="card settings-section h-100">
                <div class="card-header">
                    <span class="settings-icon bg-label-success"><i class="icon-base bx bx-check-shield" aria-hidden="true"></i></span>
                    <div class="flex-grow-1">
                        <h5 class="card-title">Two-factor sign-in</h5>
                        <small class="text-muted">Signing in needs your password and a code from the authenticator app.</small>
                    </div>
                    <span class="badge bg-label-success">On</span>
                </div>
                <div class="card-body d-flex flex-column">
                    <div class="settings-status mb-3">
                        <i class="icon-base bx bx-check-circle text-success" style="font-size:1.5rem" aria-hidden="true"></i>
                        <div>
                            <div class="fw-semibold text-success-emphasis">The authenticator app is set up</div>
                            <small class="text-body-secondary">
                                {{ $user->two_factor_confirmed_at ? 'Since '.$user->two_factor_confirmed_at->format('M j, Y') : 'Codes come from your phone' }}
                            </small>
                        </div>
                    </div>
                    <p class="mb-4">
                        New phone, or lost this one? Set the app up again: the old phone's codes stop working.
                        Without the phone, enter one of your recovery codes instead of the app's code.
                    </p>

                    <form method="POST" action="{{ route('settings.two-factor.reset') }}" class="settings-action">
                        @csrf
                        <div class="row g-2 mb-3">
                            <div class="col-sm-6">
                                <label for="two_factor_password" class="form-label">Current password</label>
                                <div class="input-group input-group-merge form-password-toggle @error('two_factor_password') is-invalid @enderror">
                                    <input type="password"
                                           id="two_factor_password"
                                           name="two_factor_password"
                                           class="form-control @error('two_factor_password') is-invalid @enderror"
                                           required
                                           autocomplete="current-password">
                                    <span class="input-group-text cursor-pointer" title="Show or hide">
                                        <i class="icon-base bx bx-hide" aria-hidden="true"></i>
                                    </span>
                                </div>
                                @error('two_factor_password')
                                    <div class="invalid-feedback d-block">{{ $message }}</div>
                                @enderror
                            </div>
                            <div class="col-sm-6">
                                <label for="two_factor_code" class="form-label">Code from the app, or a recovery code</label>
                                <input type="text"
                                       id="two_factor_code"
                                       name="two_factor_code"
                                       class="form-control @error('two_factor_code') is-invalid @enderror"
                                       required
                                       maxlength="32"
                                       autocomplete="one-time-code"
                                       autocapitalize="characters"
                                       spellcheck="false"
                                       placeholder="123456">
                                @error('two_factor_code')
                                    <div class="invalid-feedback d-block">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary text-nowrap settings-action__button">Set up on a new phone</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-xl-6">
            <div class="card settings-section h-100" id="recoveryCodesCard">
                <div class="card-header">
                    <span class="settings-icon bg-label-{{ $codeTone === 'secondary' ? 'warning' : $codeTone }}"><i class="icon-base bx bx-key" aria-hidden="true"></i></span>
                    <div class="flex-grow-1">
                        <h5 class="card-title">Recovery codes</h5>
                        <small class="text-muted">For a forgotten password or a lost phone: each code works once.</small>
                    </div>
                    <span class="badge bg-label-{{ $codeTone }}">
                        {{ $codesMade ? "{$codesLeft} of {$codeTotal} left" : 'None yet' }}
                    </span>
                </div>
                <div class="card-body d-flex flex-column">
                    @if (! session('recovery_codes') && $user->hasOldRecoveryCodes())
                        <div class="alert alert-warning d-flex align-items-start gap-2 small mb-4" role="alert">
                            <i class="icon-base bx bx-shield-quarter mt-1" aria-hidden="true"></i>
                            <span><strong>Make a new set of codes.</strong> Yours are the old 6-digit kind, short enough
                                to guess over time. New codes are 10 letters and digits; making them retires the old ones.</span>
                        </div>
                    @endif

                    @if (session('recovery_codes'))
                        <div id="recoveryCodePrint" class="mb-4">
                            <div class="alert alert-warning d-flex align-items-start gap-2 small d-print-none" role="alert">
                                <i class="icon-base bx bx-error mt-1" aria-hidden="true"></i>
                                <span><strong>Write these down or print them now.</strong> They will not be shown again.
                                    A copy was downloaded to this computer (<em>CRMS recovery codes</em>): keep it somewhere safe.</span>
                            </div>
                            <h6 class="d-none d-print-block mb-3">CRMS recovery codes · {{ $user->username }} · {{ now()->format('M j, Y') }}</h6>
                            <ol class="recovery-codes list-unstyled mb-3" id="recoveryCodeList">
                                @foreach (session('recovery_codes') as $code)
                                    {{-- The gap is CSS, not a character, so a copied code is just its 10 characters. --}}
                                    <li><span class="me-2">{{ substr($code, 0, 5) }}</span>{{ substr($code, 5) }}</li>
                                @endforeach
                            </ol>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-outline-secondary btn-sm d-print-none" id="printRecoveryCodes"
                                        data-username="{{ $user->username }}" data-date="{{ now()->format('F j, Y') }}">
                                    <i class="icon-base bx bx-printer me-1" aria-hidden="true"></i>Print codes
                                </button>
                                <button type="button" class="btn btn-outline-secondary btn-sm d-print-none" id="downloadRecoveryCodes"
                                        data-auto="1" data-day="{{ now()->format('Y-m-d') }}">
                                    <i class="icon-base bx bx-download me-1" aria-hidden="true"></i>Download codes
                                </button>
                            </div>
                        </div>
                    @endif

                    @if ($codesMade)
                        <div class="mb-3">
                            <div class="d-flex justify-content-between small mb-1">
                                <span class="text-body-secondary">Codes left</span>
                                <span class="fw-semibold">{{ $codesLeft }} of {{ $codeTotal }}</span>
                            </div>
                            <div class="progress settings-meter" role="progressbar" aria-label="Recovery codes left"
                                 aria-valuenow="{{ $codesLeft }}" aria-valuemin="0" aria-valuemax="{{ $codeTotal }}">
                                <div class="progress-bar bg-{{ $codeTone }}" style="width: {{ $codePercent }}%"></div>
                            </div>
                        </div>
                    @endif

                    <p class="mb-4">
                        Forgot your password? Press <strong>Forgot password?</strong> on the sign-in page and enter one of
                        these codes to choose a new one. Making a new set stops the old codes from working.
                    </p>

                    <form method="POST" action="{{ route('settings.recovery-codes.generate') }}" class="settings-action">
                        @csrf
                        <div class="row g-2 mb-3">
                            <div class="col-sm-6">
                                <label for="recovery_password" class="form-label">Current password</label>
                                <div class="input-group input-group-merge form-password-toggle @error('recovery_password') is-invalid @enderror">
                                    <input type="password"
                                           id="recovery_password"
                                           name="recovery_password"
                                           class="form-control @error('recovery_password') is-invalid @enderror"
                                           required
                                           autocomplete="current-password">
                                    <span class="input-group-text cursor-pointer" title="Show or hide">
                                        <i class="icon-base bx bx-hide" aria-hidden="true"></i>
                                    </span>
                                </div>
                                @error('recovery_password')
                                    <div class="invalid-feedback d-block">{{ $message }}</div>
                                @enderror
                            </div>
                            <div class="col-sm-6">
                                <label for="recovery_app_code" class="form-label">Code from the app</label>
                                <input type="text"
                                       id="recovery_app_code"
                                       name="recovery_app_code"
                                       class="form-control @error('recovery_app_code') is-invalid @enderror"
                                       required
                                       inputmode="numeric"
                                       maxlength="32"
                                       autocomplete="one-time-code"
                                       placeholder="123456">
                                @error('recovery_app_code')
                                    <div class="invalid-feedback d-block">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary text-nowrap settings-action__button">
                            {{ $codesMade ? 'Make new codes' : 'Make 10 codes' }}
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

@endsection


@push('scripts')
    <script @nonce>
        // The new codes as a text file: downloaded by itself as soon as they are shown
        // (they are shown once), and again with Download codes.
        (() => {
            const button = document.getElementById('downloadRecoveryCodes');
            if (!button) return;
            const print = document.getElementById('printRecoveryCodes');
            const download = () => {
                const codes = [...document.querySelectorAll('#recoveryCodeList li')].map((li) => li.textContent.replace(/\s+/g, ' ').trim());
                if (codes.length === 0) return;
                const text = [
                    'CRMS recovery codes',
                    `${print?.dataset.username ?? ''} - made ${print?.dataset.date ?? ''}`,
                    '',
                    ...codes.map((code, index) => `${String(index + 1).padStart(2, ' ')}.  ${code}`),
                    '',
                    'Forgot your password? On the sign-in page press "Forgot password?", enter your username',
                    'and one of these codes, then choose a new password. Each code works once.',
                    'Making a new set in Account Settings stops these from working. Keep this file safe.',
                    '',
                ].join('\r\n');
                const url = URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' }));
                const link = document.createElement('a');
                link.href = url;
                link.download = `CRMS recovery codes - ${button.dataset.day}.txt`;
                document.body.append(link);
                link.click();
                link.remove();
                window.setTimeout(() => URL.revokeObjectURL(url), 1000);
            };
            button.addEventListener('click', download);
            if (button.dataset.auto === '1') window.setTimeout(download, 300);
        })();

        // Print the codes alone, on one page: a small page of their own in a hidden
        // frame (printing this page would carry every card along, over several pages).
        document.getElementById('printRecoveryCodes')?.addEventListener('click', (event) => {
            const button = event.currentTarget;
            const codes = [...document.querySelectorAll('#recoveryCodeList li')].map((li) => li.textContent.replace(/\s+/g, ' ').trim());
            if (codes.length === 0) return;
            const escape = (text) => String(text).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
            const frame = document.createElement('iframe');
            frame.setAttribute('aria-hidden', 'true');
            frame.style.cssText = 'position:fixed;inline-size:0;block-size:0;border:0;inset:0 auto auto 0;visibility:hidden';
            document.body.append(frame);
            const doc = frame.contentDocument;
            doc.open();
            doc.write(`<!doctype html><html><head><meta charset="utf-8"><title>CRMS recovery codes</title><style>
                @page { size: A4 portrait; margin: 18mm; }
                * { box-sizing: border-box; }
                body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #222; }
                h1 { margin: 0 0 4px; font-size: 20px; }
                .meta { margin: 0 0 18px; font-size: 12px; color: #555; }
                ol { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px 16px; margin: 0 0 18px; padding: 0; list-style: none; counter-reset: code; }
                li { counter-increment: code; display: flex; align-items: center; gap: 12px; padding: 10px 14px; border: 1px dashed #999; border-radius: 6px;
                     font: 600 20px/1.2 ui-monospace, Consolas, "Courier New", monospace; letter-spacing: .12em; break-inside: avoid; }
                li::before { content: counter(code) "."; min-inline-size: 2ch; font: 400 12px system-ui, sans-serif; color: #777; letter-spacing: 0; }
                .note { font-size: 12px; line-height: 1.5; color: #444; border-top: 1px solid #ddd; padding-top: 10px; }
                .page { break-after: avoid; page-break-after: avoid; }
            </style></head><body><div class="page">
                <h1>CRMS recovery codes</h1>
                <p class="meta">${escape(button.dataset.username)} &middot; made ${escape(button.dataset.date)}</p>
                <ol>${codes.map((code) => `<li>${escape(code)}</li>`).join('')}</ol>
                <p class="note">Forgot your password? On the sign-in page press <strong>Forgot password?</strong>, enter your username and one of
                these codes, then choose a new password. Each code works once. Making a new set in Account Settings stops these from working.
                Keep this page somewhere safe.</p>
            </div></body></html>`);
            doc.close();
            const done = () => window.setTimeout(() => frame.remove(), 1000);
            frame.contentWindow.addEventListener('afterprint', done);
            window.setTimeout(() => {
                frame.contentWindow.focus();
                frame.contentWindow.print();
                // Some browsers send no afterprint: the frame goes anyway after a while.
                window.setTimeout(done, 60000);
            }, 50);
        });
    </script>
@endpush
