<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertLog;
use DreamFactory\Core\Alerts\Models\AlertRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Whether messages of a channel arrive: how the last one went, when one was
 * delivered last, and since when they fail. Times are UTC.
 */
final class ChannelState
{
    /** Nothing was sent to the present address yet. */
    public const UNTRIED = 'untried';
    public const DELIVERS = 'delivers';
    /** The last message arrived, but not at all recipients. */
    public const PARTLY = 'partly';
    public const FAILS = 'fails';

    /** The columns of a channel that nothing was sent to. */
    public const NONE = [
        'last_test_at' => null, 'last_ok' => null, 'last_error' => null,
        'last_delivered_at' => null, 'last_failed_at' => null, 'failing_since' => null, 'last_server' => null,
    ];

    /**
     * `state`: untried, delivers, partly or fails. `waiting`: rules whose message could not be delivered and is
     * tried again. `last_server`: the email service and mail server of the last message.
     *
     * @param iterable<AlertChannel> $channels
     * @return array<int, array{state: string, last_delivered_at: ?string, last_failed_at: ?string, failing_since: ?string, last_server: ?array, waiting: int}> by id
     */
    public static function of(iterable $channels): array
    {
        $waiting = [];
        if (State::exists()) {
            $rules = DB::table(State::TABLE)->where('subject', State::RETRY)->pluck('rule_id')->all();
            $waiting = array_count_values(AlertRule::whereIn('id', $rules)->where('is_active', true)->pluck('channel_id')->filter()->all());
        }
        $states = [];
        foreach ($channels as $channel) {
            $failed = $channel->last_ok === false;
            $delivered = self::time($channel->last_delivered_at) ?? self::deliveredBefore($channel);
            $states[(int) $channel->id] = [
                'state' => match (true) {
                    $channel->last_ok === null => self::UNTRIED,
                    !$failed                   => self::DELIVERS,
                    $delivered !== null && $channel->failing_since === null && $channel->last_delivered_at !== null => self::PARTLY,
                    default                    => self::FAILS,
                },
                'last_delivered_at' => $delivered,
                'last_failed_at'    => self::time($channel->last_failed_at) ?? ($failed && self::isOld($channel) ? self::logged($channel, 'failed') : null),
                'failing_since'     => self::time($channel->failing_since),
                'last_server'       => $channel->last_server,
                'waiting'           => $waiting[$channel->id] ?? 0,
            ];
        }

        return $states;
    }

    /** The last delivery before these times were kept: the log of alerts has it, or the test of the channel. */
    public static function deliveredBefore(AlertChannel $channel): ?string
    {
        return self::isOld($channel) ? max(self::logged($channel, 'sent'), $channel->last_ok ? self::time($channel->last_test_at) : null) : null;
    }

    /** Something was sent to the present address, and none of it since these times are kept. */
    private static function isOld(AlertChannel $channel): bool
    {
        return $channel->last_ok !== null && !$channel->last_delivered_at && !$channel->last_failed_at;
    }

    /** The last entry of the log with a message of its own, not of an earlier channel with the same id. */
    private static function logged(AlertChannel $channel, string $status): ?string
    {
        $at = AlertLog::where('channel_id', $channel->id)->where('status', $status)
            ->when($channel->created_at, fn ($q, $made) => $q->where('created_at', '>=', $made))
            ->when($status === 'sent', fn ($q) => $q->whereNull('error_message'))->max('created_at');

        return $at === null ? null : State::text(Carbon::parse($at)->getTimestamp());
    }

    private static function time(mixed $value): ?string
    {
        return $value ? substr((string) $value, 0, 19) : null;
    }
}
