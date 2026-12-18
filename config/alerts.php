<?php

return [
    // Master switch.
    'enabled' => env('DF_ALERTS_ENABLED', true),

    // Barebones default channel. The productized version stores channels +
    // rules in the DB (alert_channels / alert_rules) and matches per-event;
    // this single env-driven webhook is the MVP delivery target.
    // Channel URLs added through the API must resolve to public addresses,
    // or to hosts listed in DF_OUTBOUND_ALLOWED_HOSTS; this URL is always
    // accepted as configured (see Support\ChannelWebhook).
    'webhook_url' => env('DF_ALERTS_WEBHOOK_URL'),
];
