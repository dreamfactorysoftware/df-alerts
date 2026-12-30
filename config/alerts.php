<?php

return [
    // Master switch.
    'enabled' => env('DF_ALERTS_ENABLED', true),

    // Rules on failing APIs also ask the APIs whether they answer
    // (see Support\Health).
    'check_apis' => env('DF_ALERTS_CHECK_APIS', true),

    // What this server is called in e-mails, for example "Production". Without
    // it, the name or the host of the public address (see Support\Place).
    'instance' => env('DF_ALERTS_INSTANCE'),

    // Time zone of the times in messages, for example "Europe/Berlin". A
    // channel can have its own. Without it, the one kept with the public
    // address, else the one of the application.
    'timezone' => env('DF_ALERTS_TIMEZONE'),

    // Barebones default channel. The productized version stores channels +
    // rules in the DB (alert_channels / alert_rules) and matches per-event;
    // this single env-driven webhook is the MVP delivery target.
    // Channel URLs added through the API must resolve to public addresses,
    // or to hosts listed in DF_OUTBOUND_ALLOWED_HOSTS; this URL is always
    // accepted as configured (see Support\ChannelWebhook).
    'webhook_url' => env('DF_ALERTS_WEBHOOK_URL'),
];
