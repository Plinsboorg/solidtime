<?php

declare(strict_types=1);

return [
    /*
     * Recurring local plan items
     */
    'series' => [
        // Occurrences are stored up to this many days ahead; series without an end are extended daily
        'horizon_days' => (int) env('PLAN_SERIES_HORIZON_DAYS', 400),
        // Upper limit of occurrences that one rule creates at once
        'max_occurrences' => (int) env('PLAN_SERIES_MAX_OCCURRENCES', 750),
    ],

    /*
     * Read-only iCal feeds ("ics" plan calendars)
     */
    'ics' => [
        // How often the scheduler refreshes every feed
        'sync_interval_minutes' => (int) env('PLAN_ICS_SYNC_INTERVAL_MINUTES', 15),
        // Occurrences of recurring events are stored for this window around today
        'window_past_days' => (int) env('PLAN_ICS_WINDOW_PAST_DAYS', 90),
        'window_future_days' => (int) env('PLAN_ICS_WINDOW_FUTURE_DAYS', 365),
        'timeout_seconds' => (int) env('PLAN_ICS_TIMEOUT_SECONDS', 20),
        'max_bytes' => (int) env('PLAN_ICS_MAX_BYTES', 10 * 1024 * 1024),
        // Feeds on private/loopback addresses are refused unless this is enabled (server-side request forgery guard)
        'allow_private_hosts' => (bool) env('PLAN_ICS_ALLOW_PRIVATE_HOSTS', false),
    ],
];
