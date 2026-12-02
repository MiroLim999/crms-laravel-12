{{-- For resources/js/idle-signout.js: signed in, how long a page may sit unused
     before the browser signs out; signed out, the browser forgets what it kept. --}}
@auth
    <meta name="crms-idle-minutes" content="{{ (int) config('crms.session.idle_minutes', 30) }}">
    <meta name="crms-logout-url" content="{{ route('logout') }}">
    <meta name="crms-login-url" content="{{ route('login') }}">
@else
    <meta name="crms-signed-out" content="1">
@endauth
