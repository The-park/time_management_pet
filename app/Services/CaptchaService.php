<?php

namespace App\Services;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Hardened math + honeypot CAPTCHA. No third-party dependency.
 *
 * Why this design (v2):
 *   - Self-hosted, works on cPanel-style shared hosting with no API keys.
 *   - The math challenge is generated server-side and stored in cache against
 *     a short-lived random token. The challenge question is NEVER rendered
 *     as plain text in the HTML — the partial points at /captcha/img/{token}.svg
 *     which streams an obfuscated SVG containing jittered/rotated digits,
 *     wavy distortion paths, and noise dots. HTML scrapers see only an
 *     <img> tag; to read the question they'd have to OCR the SVG.
 *   - A small proof-of-work nonce (SHA-256 with 4 leading hex zeros, ~65k
 *     average tries / ~80ms on a modern phone) must accompany the answer.
 *     Cheap for one human, painful for a scraper farming millions per minute.
 *   - A "submitted too quickly" timing gate (>=800ms after challenge issue)
 *     trips bots that instant-submit and per-IP rate-limiting (30/min) caps
 *     the brute force window if someone tries to spray attempts.
 *   - Honeypot text field stays — bots that auto-fill every input still trip.
 *   - Tokens are single-use: verify() pulls the entry out of cache so a
 *     stolen token can't be replayed.
 */
class CaptchaService
{
    private const CACHE_PREFIX = 'captcha:';
    private const TTL_MINUTES = 15;

    /** Minimum milliseconds between issuing a challenge and accepting an answer. */
    private const MIN_SUBMIT_MS = 800;

    /** Default proof-of-work difficulty (number of leading hex zeros in the digest). */
    private const POW_DIFFICULTY = 4;

    /** Per-IP rate limiter bucket for verify() attempts. */
    private const VERIFY_LIMIT_KEY = 'captcha-verify';
    private const VERIFY_MAX_ATTEMPTS = 30;
    private const VERIFY_DECAY_SECONDS = 60;

    /**
     * Generate a fresh challenge and stash everything needed to verify it.
     * The returned shape intentionally omits the question literal — the
     * partial uses `image_url` to render an SVG instead.
     *
     * @return array{token:string,image_url:string,pow_salt:string,pow_difficulty:int}
     */
    public function challenge(): array
    {
        $a = random_int(1, 9);
        $b = random_int(1, 9);
        $useMul = random_int(0, 1) === 1;
        $op = $useMul ? '×' : '+';
        $answer = $useMul ? $a * $b : $a + $b;

        $token = (string) Str::uuid();
        $powSalt = bin2hex(random_bytes(8));
        $createdAtMs = (int) round(microtime(true) * 1000);

        Cache::put(self::CACHE_PREFIX.$token, [
            'answer' => $answer,
            // The literal question text is needed only for the SVG renderer.
            // Stays out of HTML — only the SVG endpoint reads it back.
            'question' => "What is {$a} {$op} {$b}?",
            'pow_salt' => $powSalt,
            'pow_difficulty' => self::POW_DIFFICULTY,
            'created_at_ms' => $createdAtMs,
        ], now()->addMinutes(self::TTL_MINUTES));

        return [
            'token' => $token,
            'image_url' => route('captcha.image', ['token' => $token]),
            'pow_salt' => $powSalt,
            'pow_difficulty' => self::POW_DIFFICULTY,
        ];
    }

    /**
     * Render the cached question as a noisy SVG image. Returns a 404 if the
     * token is unknown or expired. The image deliberately uses jittered
     * positions, rotation, varying fill colours, wavy distortion paths, and
     * noise dots so a naive OCR pass has work to do. No inline JS.
     */
    public function renderSvg(string $token): Response
    {
        $entry = Cache::get(self::CACHE_PREFIX.$token);
        if (! is_array($entry) || ! isset($entry['question'])) {
            return response('Not found', 404);
        }

        $svg = $this->buildSvg((string) $entry['question']);

        return response($svg, 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Build the SVG bytes for a given question literal. Pure function; no I/O.
     */
    private function buildSvg(string $question): string
    {
        $width = 210;
        $height = 56;
        $palette = ['#0f172a', '#1e293b', '#334155', '#475569', '#3b0764', '#1e3a8a'];
        preg_match('/(\d+)\s*([+?])\s*(\d+)/u', $question, $matches);
        $expression = isset($matches[1], $matches[2], $matches[3])
            ? $matches[1].' '.$matches[2].' '.$matches[3].' = ?'
            : '?';
        $chars = preg_split('//u', $expression, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $parts = ['<?xml version="1.0" encoding="UTF-8"?>'];
        $parts[] = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d" role="img" aria-label="Math challenge image">',
            $width, $height, $width, $height
        );
        $parts[] = sprintf('<rect width="%d" height="%d" fill="#e2e8f0" rx="6" ry="6"/>', $width, $height);

        $dotCount = random_int(10, 20);
        for ($i = 0; $i < $dotCount; $i++) {
            $parts[] = sprintf(
                '<circle cx="%d" cy="%d" r="%d" fill="%s" fill-opacity="%.2f"/>',
                random_int(2, $width - 2), random_int(2, $height - 2), random_int(1, 2),
                $palette[array_rand($palette)], random_int(20, 55) / 100
            );
        }

        // Digits and operators are vector strokes, never XML text nodes.
        foreach ($chars as $i => $char) {
            $glyph = $this->glyphPath($char);
            if ($glyph === null) continue;
            $x = 14 + ($i * 18) + random_int(-1, 1);
            $y = 15 + random_int(-3, 3);
            $rotation = random_int(-8, 8);
            $parts[] = sprintf(
                '<path d="%s" fill="none" stroke="%s" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" transform="translate(%d %d) rotate(%d 5 12)"/>',
                $glyph, $palette[array_rand($palette)], $x, $y, $rotation
            );
        }

        $waveCount = random_int(2, 4);
        for ($w = 0; $w < $waveCount; $w++) {
            $yStart = random_int(8, $height - 8);
            $segments = 4;
            $segWidth = $width / $segments;
            $d = sprintf('M0 %d', $yStart);
            for ($s = 1; $s <= $segments; $s++) {
                $d .= sprintf(
                    ' Q%d %d %d %d',
                    (int) round($segWidth * ($s - 0.5)), random_int(2, $height - 2),
                    (int) round($segWidth * $s), random_int(8, $height - 8)
                );
            }
            $parts[] = sprintf(
                '<path d="%s" stroke="%s" stroke-width="1.5" fill="none" stroke-opacity="%.2f" stroke-linecap="round"/>',
                $d, $palette[array_rand($palette)], random_int(35, 70) / 100
            );
        }
        $parts[] = '</svg>';
        return implode('', $parts);
    }

    private function glyphPath(string $char): ?string
    {
        $segments = [
            'a' => 'M2 0H8', 'b' => 'M10 0V10', 'c' => 'M10 14V24',
            'd' => 'M2 24H8', 'e' => 'M0 14V24', 'f' => 'M0 0V10',
            'g' => 'M2 12H8',
        ];
        $digits = [
            '0' => 'abcdef', '1' => 'bc', '2' => 'abged', '3' => 'abgcd',
            '4' => 'fgbc', '5' => 'afgcd', '6' => 'afgecd', '7' => 'abc',
            '8' => 'abcdefg', '9' => 'abfgcd',
        ];
        if (isset($digits[$char])) {
            return implode(' ', array_map(
                fn ($segment) => $segments[$segment],
                str_split($digits[$char])
            ));
        }
        return match ($char) {
            '+' => 'M5 2V22 M0 12H10',
            '?' => 'M1 2L9 22 M9 2L1 22',
            '=' => 'M0 8H10 M0 17H10',
            '?' => 'M1 5Q1 0 5 0Q10 0 10 5Q10 10 5 12V16 M5 22V24',
            default => null,
        };
    }

    private function answerMatches(string $answer, int $expected): bool
    {
        $answer = trim($answer);
        if (! preg_match('/^\d{1,2}$/D', $answer)) return false;
        return (int) $answer === $expected;
    }

    /**
     * Single-use verify. Pulls the entry out of cache so the same token
     * can't be replayed. Now also enforces:
     *   - honeypot empty (legacy)
     *   - answer matches
     *   - proof-of-work nonce produces SHA-256(salt:nonce) with the required
     *     number of leading hex zeros
     *   - submission timing >= MIN_SUBMIT_MS
     *   - per-IP rate limit on verify attempts
     *
     * @param string|null $ip Caller IP for per-IP throttling. Pass null to
     *                         skip the rate-limiter (e.g. in unit tests).
     */
    public function verify(
        ?string $token,
        ?string $answer,
        ?string $honeypot = null,
        ?string $powNonce = null,
        ?string $ip = null,
    ): bool {
        // Per-IP rate limiter on verify attempts. We hit it BEFORE pulling
        // the cache so a flood from one source can't burn through TTLs.
        if ($ip !== null) {
            $limiterKey = self::VERIFY_LIMIT_KEY.'|'.$ip;
            if (RateLimiter::tooManyAttempts($limiterKey, self::VERIFY_MAX_ATTEMPTS)) {
                return false;
            }
            RateLimiter::hit($limiterKey, self::VERIFY_DECAY_SECONDS);
        }

        if (! empty($honeypot)) {
            // Bot. Don't even check the math.
            if ($token) {
                Cache::forget(self::CACHE_PREFIX.$token);
            }
            return false;
        }
        if (! $token || ! is_string($answer) || trim($answer) === '') {
            return false;
        }

        $entry = Cache::pull(self::CACHE_PREFIX.$token);
        if (! is_array($entry)) {
            return false;
        }

        // Answer check.
        if (! isset($entry['answer']) || ! $this->answerMatches($answer, (int) $entry['answer'])) {
            return false;
        }

        // Timing: too fast = bot.
        $createdAtMs = (int) ($entry['created_at_ms'] ?? 0);
        $nowMs = (int) round(microtime(true) * 1000);
        if ($createdAtMs <= 0 || ($nowMs - $createdAtMs) < self::MIN_SUBMIT_MS) {
            return false;
        }

        // Proof-of-work.
        $salt = (string) ($entry['pow_salt'] ?? '');
        $difficulty = (int) ($entry['pow_difficulty'] ?? 0);
        if ($salt === '' || $difficulty <= 0) {
            return false;
        }
        if (! is_string($powNonce) || $powNonce === '') {
            return false;
        }
        // Cap nonce length so a malicious client can't force us to hash a
        // megabyte. The browser produces a short decimal — anything longer
        // than 32 chars is bogus.
        if (strlen($powNonce) > 32) {
            return false;
        }
        $digest = hash('sha256', $salt.':'.$powNonce);
        $needed = str_repeat('0', $difficulty);
        if (! str_starts_with($digest, $needed)) {
            return false;
        }

        return true;
    }

    /**
     * Failure-reason helper for the validation rule to surface a more
     * specific message. Returns one of:
     *   'ok'           — verified
     *   'rate'         — per-IP rate limit exceeded
     *   'honeypot'     — honeypot tripped
     *   'token'        — missing / expired / wrong-shape entry
     *   'answer'       — wrong number
     *   'timing'       — submitted too fast
     *   'pow'          — missing / invalid proof-of-work nonce
     *
     * Mirrors verify() so a single source of truth.
     */
    public function verifyDetailed(
        ?string $token,
        ?string $answer,
        ?string $honeypot = null,
        ?string $powNonce = null,
        ?string $ip = null,
    ): string {
        if ($ip !== null) {
            $limiterKey = self::VERIFY_LIMIT_KEY.'|'.$ip;
            if (RateLimiter::tooManyAttempts($limiterKey, self::VERIFY_MAX_ATTEMPTS)) {
                return 'rate';
            }
            RateLimiter::hit($limiterKey, self::VERIFY_DECAY_SECONDS);
        }

        if (! empty($honeypot)) {
            if ($token) {
                Cache::forget(self::CACHE_PREFIX.$token);
            }
            return 'honeypot';
        }
        if (! $token || ! is_string($answer) || trim($answer) === '') {
            return 'answer';
        }

        $entry = Cache::pull(self::CACHE_PREFIX.$token);
        if (! is_array($entry)) {
            return 'token';
        }

        if (! isset($entry['answer']) || ! $this->answerMatches($answer, (int) $entry['answer'])) {
            return 'answer';
        }

        $createdAtMs = (int) ($entry['created_at_ms'] ?? 0);
        $nowMs = (int) round(microtime(true) * 1000);
        if ($createdAtMs <= 0 || ($nowMs - $createdAtMs) < self::MIN_SUBMIT_MS) {
            return 'timing';
        }

        $salt = (string) ($entry['pow_salt'] ?? '');
        $difficulty = (int) ($entry['pow_difficulty'] ?? 0);
        if ($salt === '' || $difficulty <= 0 || ! is_string($powNonce) || $powNonce === '' || strlen($powNonce) > 32) {
            return 'pow';
        }
        $digest = hash('sha256', $salt.':'.$powNonce);
        $needed = str_repeat('0', $difficulty);
        if (! str_starts_with($digest, $needed)) {
            return 'pow';
        }

        return 'ok';
    }
}
