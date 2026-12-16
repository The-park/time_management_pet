<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ config('app.name', 'Time Management Pet') }} · Admin</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="app-shell guest-shell admin-guest-shell">
        <div class="guest-main">
            <div class="guest-brand">
                <span class="app-brand-icon" aria-hidden="true">T</span>
                <div>
                    <div>Admin Console</div>
                    <small>Time Management Pet</small>
                </div>
            </div>

            <div class="guest-card">
                @yield('content')
            </div>

            <p class="guest-note">
                Restricted to authorised personnel. Activity is logged.
            </p>
        </div>
    </body>
</html>
