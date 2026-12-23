<?php

test('dashboard predictor learns transition and time specific durations', function () {
    $source = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($source)
        ->toContain('transitionDurations')
        ->toContain('timeDurations')
        ->toContain('bumpNestedDuration(state.transitionDurations')
        ->toContain('bumpNestedDuration(state.timeDurations')
        ->toContain('const predictedDuration = (state, k, prevKey, bucket) =>');
});

test('dashboard predictor sizes generated rows from learned durations', function () {
    $source = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($source)
        ->toMatch('/const predictedMinutes = pick[\s\S]{0,180}predictedDuration\(state, pick\.key, prevKey, bucket\)/')
        ->toMatch('/const slotEnd = Math\.min\(cursor \+ predictedMinutes, endMin\)/')
        ->toContain('block${slots.length === 1 ?');
});

// Regression anchors for the 2026-12-21 prediction-accuracy fix.
// See PREDICTION_FIX_TRACKER.md for the full diagnosis and rationale.
test('dashboard predictor keys activities by stable identity, not raw reason text', function () {
    $source = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($source)
        ->toContain('activityKeyOf')
        ->toContain('canonicalReason')
        ->toContain('REASON_MODIFIER_TOKENS')
        ->toContain('const named = activityKey(block?.customLabelName || \'\');');
});

test('dashboard predictor normalizes frequency by total decay weight', function () {
    $source = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($source)
        ->toContain('state.totalWeight += w;')
        ->toContain('const freq   = (state.freq[k] || 0) / freqTotal;')
        // The old raw-count denominator double-counted recency — it must
        // never come back.
        ->not->toContain('const freq   = (state.freq[k] || 0) / Math.max(1, state.totalBlocks);');
});

test('dashboard predictor feedback stores the canonical activity key', function () {
    $source = file_get_contents(resource_path('views/dashboard.blade.php'));

    expect($source)
        ->toContain('canonicalKey: slot.predicted?.key || slot.key || null,')
        ->toContain("const labelKey = e.key || activityKey(e.predicted?.label || '');");
});
