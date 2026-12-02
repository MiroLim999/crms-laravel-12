@extends('layouts.guest')

@section('title', 'Authenticator code')
@section('heading', 'Enter your code')
@section('subheading', 'Open the authenticator app on your phone and type the 6-digit code it shows for CRMS.')

@section('content')
    {{-- novalidate: the page's own messages show under each field. --}}
    <form method="POST" action="{{ route('two-factor.challenge.store') }}" class="mb-6" novalidate>
        @csrf

        <div class="mb-6">
            <label for="code" class="form-label">Authenticator code</label>
            <input type="text" id="code" name="code" inputmode="numeric" maxlength="32" data-code-spacing
                class="form-control form-control-lg font-monospace text-center @error('code') is-invalid @enderror"
                placeholder="123 456" autofocus autocomplete="one-time-code" spellcheck="false">
            @error('code')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
            {{-- resources/js/code-countdown.js counts down by this computer's clock, which checks the code. --}}
            <div class="form-text code-countdown" data-code-countdown data-server-time="{{ now()->getTimestampMs() }}">
                <span data-code-countdown-text>A new code every 30 seconds. Each code works once.</span>
                <span class="code-countdown__meter" data-code-countdown-meter hidden aria-hidden="true">
                    <span class="code-countdown__bar" data-code-countdown-bar></span>
                </span>
            </div>
            @if ($errors->has('code'))
                <div class="form-text">Code not working? If your app lists CRMS more than once, use the entry you added last
                    and delete the old ones. Also check that the phone's clock is set to automatic time.</div>
            @endif
        </div>

        {{-- Not offered right after a password reset with a recovery code (User::needsAppCode). --}}
        @unless ($appOnly ?? false)
        <details class="mb-6" @if ($errors->has('recovery_code')) open @endif>
            <summary class="mb-2">Phone not at hand? Use a recovery code</summary>
            <label for="recovery_code" class="form-label">Recovery code</label>
            <input type="text" id="recovery_code" name="recovery_code" maxlength="32" autocapitalize="characters"
                class="form-control font-monospace @error('recovery_code') is-invalid @enderror"
                placeholder="ABCDE-12345" autocomplete="off" spellcheck="false">
            @error('recovery_code')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
            <div class="form-text">One of the codes you made in Account Settings. It works once.</div>
        </details>
        @endunless

        <button class="btn btn-primary d-grid w-100" type="submit">Sign In</button>
    </form>

    <p class="text-center mb-0">
        <a href="{{ route('login') }}">Back to sign in</a>
    </p>

    <style>
        .code-countdown__meter {
            display: block;
            block-size: 4px;
            margin-block-start: .4rem;
            border-radius: 2px;
            background: #e4e8f0;
            overflow: hidden;
        }
        .code-countdown__bar {
            display: block;
            block-size: 100%;
            inline-size: 100%;
            border-radius: inherit;
            background: #1a3466;
            /* resources/js/code-countdown.js sets its own transition: one run for the whole code. */
        }
        .code-countdown.is-soon { color: #b35c00; }
        .code-countdown.is-soon .code-countdown__bar { background: #e07b00; }
    </style>
@endsection
