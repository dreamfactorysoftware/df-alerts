<?php

return [
    // Master switch.
    'enabled' => env('DF_ALERTS_ENABLED', true),

    // Barebones default channel. The productized version stores channels +
    // rules in the DB (alert_channels / alert_rules) and matches per-event;
    // this single env-driven webhook is the MVP delivery target.
    'webhook_url' => env('DF_ALERTS_WEBHOOK_URL'),
];
