@extends('layouts.guest')

@section('title', 'Sign In')
@section('heading', 'Welcome to CRMS')
@section('subheading', 'Sign in to continue to the civil registry.')

@section('content')
    <form method="POST" action="{{ route('login.store') }}" class="mb-6">
        @csrf

        <div class="mb-6">
            <label for="username" class="form-label">Username</label>
            <input type="text" id="username" name="username" value="{{ old('username') }}"
                class="form-control @error('username') is-invalid @enderror" placeholder="Your username" required @unless($errors->has('password')) autofocus @endunless
                autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="255">
            @error('username')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>

        {{-- form-password-toggle is what helpers.js binds the eye icon to. --}}
        {{-- The link is after the password box in the page (so Tab goes username, then password)
             and is placed on the label's line with position-absolute. --}}
        <div class="mb-6 form-password-toggle position-relative">
            <div class="d-flex justify-content-between align-items-baseline">
                <label class="form-label" for="password">Password</label>
            </div>
            <div class="input-group input-group-merge @error('password') is-invalid @enderror">
                <input type="password" id="password" name="password" class="form-control" @error('password') autofocus @enderror
                    placeholder="&#xb7;&#xb7;&#xb7;&#xb7;&#xb7;&#xb7;&#xb7;&#xb7;&#xb7;&#xb7;&#xb7;&#xb7;"
                    aria-describedby="password" required autocomplete="current-password">
                <span class="input-group-text cursor-pointer">
                    <i class="icon-base bx bx-hide"></i>
                </span>
            </div>
            @error('password')
                <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
            <a href="{{ route('password.recover') }}" class="small position-absolute top-0 end-0">Forgot password?</a>
        </div>

        <div class="mb-8">
            <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox" id="remember" name="remember" value="1"
                    @checked(old('remember'))>
                <label class="form-check-label" for="remember">Remember me</label>
            </div>
        </div>

        <div class="mb-6">
            <button class="btn btn-primary d-grid w-100" type="submit">Sign In</button>
        </div>
    </form>
@endsection