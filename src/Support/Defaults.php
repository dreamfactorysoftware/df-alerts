<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertRule;

/**
 * Seeds the default channel + rules so the module works out of the box and
 * the UI has something to show. Runs once: only fills empty tables, and
 * records that somebody removed later do not come back.
 */
class Defaults
{
    public static function ensure(): void
    {
        try {
            $remembers = State::exists();
            if ($remembers && State::isSeeded()) {
                return;
            }
            if (AlertChannel::count() === 0) {
                AlertChannel::create([
                    'name'      => 'Default Slack',
                    'type'      => 'slack',
                    'config'    => ['url' => config('alerts.webhook_url')],
                    'is_active' => true,
                ]);
            }
            if (AlertRule::count() === 0) {
                $channelId = optional(AlertChannel::query()->orderBy('id')->first())->id;
                AlertRule::create(['name' => 'Role changes',    'event_pattern' => 'system.role.*',    'channel_id' => $channelId, 'severity' => 'warning', 'rate_limit_seconds' => 0, 'is_active' => true]);
                AlertRule::create(['name' => 'Service changes', 'event_pattern' => 'system.service.*', 'channel_id' => $channelId, 'severity' => 'info',    'rate_limit_seconds' => 0, 'is_active' => true]);
                AlertRule::create(['name' => 'Agent activity',  'event_pattern' => 'system.agent.*',   'channel_id' => $channelId, 'severity' => 'warning', 'rate_limit_seconds' => 0, 'is_active' => true]);
            }
            if ($remembers) {
                State::seeded();
            }
        } catch (\Throwable $e) {
            // best-effort seed
        }
    }
}
