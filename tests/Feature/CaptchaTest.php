<?php

use App\Services\CaptchaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

function validCaptchaSubmission(): array
{
    $challenge = app(CaptchaService::class)->challenge();
    $entry = Cache::get('captcha:'.$challenge['token']);
    Cache::put('captcha:'.$challenge['token'], array_merge($entry, [
        'created_at_ms' => (int) round(microtime(true) * 1000) - 5000,
    ]), now()->addMinutes(15));
    $nonce = 0;
    while (! str_starts_with(hash('sha256', $challenge['pow_salt'].':'.$nonce), '0000')) {
        $nonce++;
    }
    return [
        'captcha_token' => $challenge['token'],
        'captcha_answer' => (string) $entry['answer'],
        'captcha_pow_nonce' => (string) $nonce,
        'captcha_hp' => '',
    ];
}

it('serves a vector captcha without readable question text nodes', function () {
    /** @var CaptchaService $captcha */
    $captcha = app(CaptchaService::class);
    $challenge = $captcha->challenge();

    $response = $this->get(route('captcha.image', ['token' => $challenge['token']]));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('image/svg+xml');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    // Pull the cached question back so we know what the SVG encodes.
    // We need a fresh challenge for this assertion since the SVG render
    // doesn't pull, but a different token would have different digits.
    // We only assert that the question literal isn't leaked into the
    // HTTP response headers — the SVG body is allowed to contain the
    // characters (that's the whole point of rendering it).
    $allHeaders = '';
    foreach ($response->headers->all() as $key => $values) {
        $allHeaders .= $key.': '.implode(',', $values).'  ';
    }
    // The literal phrase 'What is' should never appear in headers.
    expect($allHeaders)->not->toContain('What is');

    // SVG content sanity: starts with <?xml or <svg.
    $body = $response->getContent();
    expect($body)->toMatch('/^<\?xml/');
    expect($body)->toContain('<svg')
        ->not->toContain('<text')
        ->not->toContain('What is');
});

it('rejects verify when the proof-of-work nonce is missing', function () {
    /** @var CaptchaService $captcha */
    $captcha = app(CaptchaService::class);
    $challenge = $captcha->challenge();

    // Pull the cache entry to learn the correct answer (we can't read
    // it from the challenge() return any more — by design).
    $entry = Cache::get('captcha:'.$challenge['token']);
    expect($entry)->toBeArray();
    $answer = (string) $entry['answer'];

    // Re-stuff the cache because we used Cache::get not pull, but verify
    // calls Cache::pull which would have removed it on first try anyway.
    // Refresh the entry with an artificially-old created_at so the
    // timing gate passes.
    Cache::put('captcha:'.$challenge['token'], array_merge($entry, [
        'created_at_ms' => (int) round(microtime(true) * 1000) - 5000,
    ]), now()->addMinutes(15));

    // Correct answer, no honeypot, BUT no proof-of-work nonce → should fail.
    $ok = $captcha->verify($challenge['token'], $answer, null, null, null);
    expect($ok)->toBeFalse();
});

it('rejects answers with non-numeric suffixes', function () {
    $submission = validCaptchaSubmission();
    $result = app(CaptchaService::class)->verifyDetailed(
        $submission['captcha_token'],
        $submission['captcha_answer'].' trailing',
        '',
        $submission['captcha_pow_nonce'],
        null,
    );
    expect($result)->toBe('answer');
});

it('requires captcha on login registration and contact', function (string $method, string $uri, array $payload) {
    $this->{$method}($uri, $payload)->assertSessionHasErrors('captcha_answer');
})->with([
    'login' => ['post', '/login', ['email' => 'person@example.com', 'password' => 'secret']],
    'registration' => ['post', '/register', [
        'name' => 'Person', 'email' => 'person@example.com',
        'password' => 'Password123!Secure', 'password_confirmation' => 'Password123!Secure',
        'timezone' => 'UTC', 'end_of_day_time' => '22:00', 'wake_up_time' => '07:00',
    ]],
    'contact' => ['post', '/contact', [
        'name' => 'Person', 'email' => 'person@example.com', 'category' => 'bug',
        'message' => 'This is a valid contact message.',
    ]],
]);

it('accepts a valid captcha on the contact form', function () {
    $response = $this->post('/contact', array_merge([
        'name' => 'Person',
        'email' => 'person@example.com',
        'category' => 'bug',
        'message' => 'This is a valid contact message.',
    ], validCaptchaSubmission()));

    $response->assertRedirect(route('contact.show'));
    $this->assertDatabaseHas('contact_messages', ['email' => 'person@example.com']);
});

it('attaches the intended route limiters', function () {
    $routes = app('router')->getRoutes();
    expect($routes->getByName('register.store')->middleware())->toContain('throttle:register');
    expect($routes->getByName('password.email')->middleware())->toContain('throttle:password-reset');
    expect(config('fortify.limiters.verification'))->toBe('verification.send');
});
