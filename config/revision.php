<?php

/*
|--------------------------------------------------------------------------
| Revision Ladder (spaced repetition) settings
|--------------------------------------------------------------------------
| See repetitive-feature.md for the full design. Values here are the
| v1 defaults; per-topic ladders live on the revision_topics row so
| changing these never rewrites a user's existing schedule.
*/

return [

    /*
     * Maximum topics surfaced in the "due today" queue per day. Overflow is
     * auto-deferred to the next day (anti-swamp rule, repetitive-feature.md
     * §4.4). Override per-environment with REVISION_DAILY_CAP.
     */
    'daily_cap' => (int) env('REVISION_DAILY_CAP', 5),

    /*
     * Default ladder: review 3 days after first capture, then 7, then 30,
     * then the topic graduates. The "Standard" preset from the spec.
     */
    'default_ladder' => [3, 7, 30],

    /*
     * Named presets offered in the UI. Custom ladders are stored per topic.
     */
    'presets' => [
        'light' => [1, 3, 7],
        'standard' => [3, 7, 30],
        'deep' => [3, 7, 30, 90],
    ],

];