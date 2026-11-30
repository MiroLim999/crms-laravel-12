@extends('layouts.guest')

@section('title', 'Set up the authenticator app')
@section('heading', 'Set up two-factor sign-in')
@section('subheading', 'Signing in to CRMS needs your password and a code from your phone.')

@section('content')
    {{-- Steps 1 and 2 beside the QR code, so the page fits the same card height as Sign In. --}}
    <div class="tfa-steps d-flex flex-column flex-sm-row align-items-center gap-4 mb-4">
        <ol class="ps-4 mb-0 flex-grow-1">
            <li class="mb-2">
                Install an authenticator app on your phone: <strong>Google Authenticator</strong>,
                Microsoft Authenticator or Authy. No internet is needed after that.
            </li>
            <li>In the app, add an account and scan this code.</li>
        </ol>

        {{-- Drawn by CRMS itself (App\Services\TwoFactor), offline. White behind it so a phone can read it in dark mode. --}}
        <div class="tfa-qr p-2 rounded border flex-shrink-0" aria-label="QR code to scan with the authenticator app" role="img">
            {!! $qrCode !!}
        </div>
    </div>

    <form method="POST" action="{{ route('two-factor.setup.store') }}" class="mb-3" novalidate>
        @csrf
        <div class="mb-4">
            <label for="code" class="form-label">3. Type the 6-digit code the app now shows</label>
            <input type="text" id="code" name="code" inputmode="numeric" maxlength="32" data-code-spacing
                class="form-control form-control-lg font-monospace text-center @error('code') is-invalid @enderror"
                placeholder="123 456" required autofocus autocomplete="one-time-code" spellcheck="false">
            @error('code')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>

        <button class="btn btn-primary d-grid w-100" type="submit">Turn On</button>
    </form>

    <form method="POST" action="{{ route('logout') }}" class="text-center">
        @csrf
        <button type="submit" class="btn btn-link btn-sm">Sign Out</button>
    </form>

    <style>
        .tfa-qr {
            background: #fff;
            line-height: 0;
        }

        .tfa-qr svg {
            display: block;
            width: 150px;
            height: 150px;
        }
    </style>
@endsection
