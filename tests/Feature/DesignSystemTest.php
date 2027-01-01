<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('all shared layouts use the professional design system', function () {
    $app = file_get_contents(resource_path('views/layouts/app.blade.php'));
    $guest = file_get_contents(resource_path('views/layouts/guest.blade.php'));
    $admin = file_get_contents(resource_path('views/layouts/admin.blade.php'));
    $adminGuest = file_get_contents(resource_path('views/layouts/admin-guest.blade.php'));
    $css = file_get_contents(resource_path('css/app.css'));

    expect($app)
        ->toContain('app-header backdrop-blur-xl')
        ->toContain('app-nav-inner flex flex-wrap items-center justify-between')
        ->toContain('app-nav-links flex flex-wrap items-center justify-end')
        ->toContain('app-main')
        ->toContain('app-footer')
        ->and($guest)->toContain('app-shell guest-shell')
        ->toContain('guest-card')
        ->and($admin)->toContain('app-shell admin-shell')
        ->toContain('admin-sidebar')
        ->and($adminGuest)->toContain('app-shell guest-shell admin-guest-shell')
        ->toContain('guest-card')
        ->and($css)->toContain('body.app-shell')
        ->toContain('Shared application, authentication, and admin design system');
});

test('landing navigation register action is clearly visible', function () {
    $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
    $css = file_get_contents(resource_path('css/app.css'));

    expect($layout)
        ->toContain('class="landing-nav-cta">Register')
        ->and($css)
        ->toContain('border: 1px solid var(--landing-accent)')
        ->toContain('background: var(--landing-surface);')
        ->toContain('color: var(--landing-accent);');
});

test('error pages use the shared design system and drop the legacy go-back button', function () {
    // The shared error layout (403/404/419/500/503) used to keep the retired
    // dark "scanlines" design, so an error during sign-in (e.g. 419 session
    // expired) teleported users to an old page with a "Go back" button that
    // bounced them into stale forms. 2027-01-01 fix: design-system rebuild.
    $errors = file_get_contents(resource_path('views/errors/layout.blade.php'));

    expect($errors)
        ->toContain('app-shell guest-shell')
        ->toContain('guest-card')
        ->not->toContain('scanlines')
        ->not->toContain('history.back()');
});
