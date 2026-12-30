<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\Alerts\Handlers\AlertEventHandler;
use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The message that tries a channel. It says in plain words what the channel
 * will tell, from the rules that send to it.
 */
final class TestMessage
{
    private const MAX_LINES = 15;

    /** What events are about, and what can happen to it, by the last part of their name. */
    private const EVENTS = [
        'system.role.'    => ['a role is', ['created' => 'created', 'modified' => 'changed', 'deleted' => 'deleted']],
        'system.service.' => ['an API is', ['created' => 'created', 'modified' => 'changed', 'deleted' => 'deleted']],
        'system.user.'    => ['a user is', ['created' => 'created', 'deleted' => 'deleted']],
        'system.agent.'   => ['an AI agent', [
            'access_requested' => 'asks for access',
            'access_approved'  => 'gets the access it asked for',
            'access_denied'    => 'is denied the access it asked for',
            'deactivated'      => 'is stopped',
            'reactivated'      => 'is started again',
            'action'           => 'reports something it did',
        ]],
    ];

    public static function for(AlertChannel $channel): Message
    {
        $told = array_values(array_unique(array_merge(...AlertRule::where('channel_id', $channel->id)
            ->where('is_active', true)->orderBy('id')->get()
            ->map(fn (AlertRule $rule) => self::says($rule))->all())));

        $lines = ['This is a test of the channel "' . $channel->name . '". Alerts arrive here.'];
        if (!config('alerts.enabled', true)) {
            $lines[] = 'Alerts are switched off on this server, so nothing else is sent at the moment.';
        } elseif (!$channel->is_active) {
            $lines[] = 'The channel is switched off, so nothing else is sent until it is switched on.';
        }
        if ($told) {
            $lines[] = 'It tells you when';
            foreach (array_slice($told, 0, self::MAX_LINES) as $what) {
                $lines[] = "- $what";
            }
            if (count($told) > self::MAX_LINES) {
                $lines[] = 'and ' . (count($told) - self::MAX_LINES) . ' more';
            }
        } else {
            $lines[] = 'No alert is set up for it yet.';
        }
        if ($links = Links::make()) {
            $lines[] = 'Change this: ' . $links->alerts();
        } else {
            $lines[] = 'Messages have no links yet, because the address of this server is not known. '
                . 'Enter it in the admin interface: Alerts, Address of this server.';
        }
        $lines[] = 'Sent ' . Clock::of($channel)->at(Carbon::now()->getTimestamp()) . '.';

        return Message::plain('Test: DreamFactory alerts arrive here', $lines);
    }

    /** @return string[] "a key is refused 5 times within 10 minutes" */
    private static function says(AlertRule $rule): array
    {
        $event = (string) $rule->event_pattern;
        if (!Conditions::has($event)) {
            return self::events($event);
        }
        if (!in_array($event, Conditions::available(), true)) {
            return [];
        }
        $settings = Conditions::settings($event, $rule->conditions);
        $key = isset($settings['app_id']) ? 'the key ' . self::key((int) $settings['app_id']) : 'a key';
        $api = isset($settings['service_id'])
            ? 'the API ' . self::api((int) $settings['service_id'])
            : 'an API';
        $often = isset($settings['count'], $settings['minutes'])
            ? ($settings['count'] == 1 ? 'once' : "{$settings['count']} times") . ' within '
                . ($settings['minutes'] == 1 ? 'a minute' : "{$settings['minutes']} minutes")
            : '';

        return [match ($event) {
            Conditions::STOPPED_CALLED => "$key is used after it was stopped, replaced or deleted",
            Conditions::REFUSED        => "$key is refused $often",
            Conditions::FAILING        => "$api fails $often and answers no call"
                . (Health::canAsk($settings['service_id'] ?? null) ? ', or does not answer when DreamFactory asks it' : ''),
            Conditions::CHANGED        => "$key is stopped, started, replaced or deleted",
            Conditions::SERVER         => 'the server has a problem with its database, cache, disk or scheduler',
        }];
    }

    /** @return string[] */
    private static function events(string $pattern): array
    {
        $says = [];
        foreach (self::EVENTS as $prefix => [$who, $verbs]) {
            $does = array_values(array_filter(
                $verbs,
                fn (string $verb) => AlertEventHandler::matches($pattern, $prefix . $verb),
                ARRAY_FILTER_USE_KEY
            ));
            if ($does) {
                $last = array_pop($does);
                $says[] = "$who " . ($does ? implode(', ', $does) . ' or ' : '') . $last;
            }
        }

        return $says ?: ["the event $pattern happens"];
    }

    private static function api(int $id): string
    {
        $api = DB::table('service')->where('id', $id)->first();

        return self::named(trim((string) ($api->label ?? '')) ?: $api?->name, $id);
    }

    /** A key that was deleted goes by the name it had. */
    private static function key(int $id): string
    {
        $name = DB::table('app')->where('id', $id)->value('name');
        if ($name === null && Schema::hasTable('app_old_key')) {
            $name = DB::table('app_old_key')->where('app_id', $id)->value('name');
        }

        return self::named($name, $id);
    }

    private static function named(?string $name, int $id): string
    {
        return $name === null || $name === '' ? "number $id" : '"' . mb_strimwidth($name, 0, 80, '…') . '"';
    }
}
