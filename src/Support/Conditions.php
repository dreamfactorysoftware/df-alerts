<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\Exceptions\BadRequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a rule can watch besides events: conditions that the minute check reads
 * from the request log (df-agents) and the change log (df-system). A rule names
 * one as its event_pattern; its settings are in the rule's conditions:
 *
 *   count, minutes  how many calls within how many minutes
 *   app_id          only this key
 *   service_id      only this API
 *
 * server.problem has no settings and reads what the server says about itself.
 *
 * A condition is offered only when the log it is read from is there.
 */
final class Conditions
{
    public const STOPPED_CALLED = 'key.stopped_called';
    public const REFUSED = 'key.refused_repeatedly';
    public const FAILING = 'api.failing';
    public const CHANGED = 'key.changed';
    public const SERVER = 'server.problem';

    public const REQUEST_LOG = 'agent_activity_ledger';
    public const CHANGE_LOG = 'system_change_log';
    /** Not a log: the checks of the server itself. */
    public const SERVER_CHECKS = 'server_checks';
    public const OLD_KEYS = 'app_old_key';

    private const MAX_COUNT = 10000;
    private const MAX_MINUTES = 60;

    private const ALL = [
        self::STOPPED_CALLED => [
            'label'    => 'Key — used after it was stopped or replaced',
            'name'     => 'Stopped or replaced key is used',
            'severity' => 'warning',
            'log'      => self::REQUEST_LOG,
            'about'    => 'app_id',
            'defaults' => [],
        ],
        self::REFUSED => [
            'label'    => 'Key — refused repeatedly',
            'name'     => 'Key is refused repeatedly',
            'severity' => 'warning',
            'log'      => self::REQUEST_LOG,
            'about'    => 'app_id',
            'defaults' => ['count' => 5, 'minutes' => 10],
        ],
        self::FAILING => [
            'label'    => 'Service — failing',
            'name'     => 'API is failing',
            'severity' => 'critical',
            'log'      => self::REQUEST_LOG,
            'about'    => 'service_id',
            'defaults' => ['count' => 5, 'minutes' => 10],
        ],
        self::CHANGED => [
            'label'    => 'Key — stopped, started, replaced or deleted',
            'name'     => 'Key is stopped, started, replaced or deleted',
            'severity' => 'info',
            'log'      => self::CHANGE_LOG,
            'about'    => 'app_id',
            'defaults' => [],
        ],
        self::SERVER => [
            'label'    => 'Server — problem with database, cache, disk or scheduler',
            'name'     => 'The server has a problem: database, cache, disk, scheduler',
            'severity' => 'critical',
            'log'      => self::SERVER_CHECKS,
            'about'    => null,
            'defaults' => [],
        ],
    ];

    public static function has(?string $event): bool
    {
        return isset(self::ALL[$event]);
    }

    /** @return string[] */
    public static function names(): array
    {
        return array_keys(self::ALL);
    }

    /** @return string[] the conditions whose log is there, none before this package's migrations have run */
    public static function available(): array
    {
        if (!State::exists()) {
            return [];
        }
        $logs = [
            self::REQUEST_LOG => Schema::hasTable(self::REQUEST_LOG)
                && Schema::hasColumns(self::REQUEST_LOG, ['outcome', 'reason', 'caller', 'console']),
            self::CHANGE_LOG  => Schema::hasTable(self::CHANGE_LOG),
            self::SERVER_CHECKS => ServerHealth::isThere(),
        ];

        return array_keys(array_filter(self::ALL, fn (array $c) => $logs[$c['log']]));
    }

    /** Entries for the list of events a rule can match. */
    public static function events(): array
    {
        return array_map(fn (string $name) => [
            'label'     => self::ALL[$name]['label'],
            'pattern'   => $name,
            'condition' => true,
            'settings'  => array_merge(array_keys(self::ALL[$name]['defaults']), array_filter([self::ALL[$name]['about']])),
            'defaults'  => (object) self::ALL[$name]['defaults'],
        ] + ($name === self::FAILING && Health::isOn()
            // The APIs are also asked, every so many minutes.
            ? ['asks_every' => intdiv(Health::EVERY_SECONDS, 60)] : []), self::available());
    }

    /** The ready rules. */
    public static function presets(): array
    {
        return array_map(fn (string $name) => [
            'event_pattern' => $name,
            'name'          => self::ALL[$name]['name'],
            'severity'      => self::ALL[$name]['severity'],
            'conditions'    => (object) self::ALL[$name]['defaults'],
        ], self::available());
    }

    /**
     * The settings of a rule with the defaults filled in, for storing.
     *
     * @throws BadRequestException
     */
    public static function checked(string $event, mixed $given): array
    {
        $given = $given ?? [];
        if (!is_array($given)) {
            throw new BadRequestException('The conditions of a rule must be an object, for example {"count": 5, "minutes": 10}.');
        }
        if (!in_array($event, self::available(), true)) {
            throw new BadRequestException("This server does not keep the log that \"$event\" is read from.");
        }
        $condition = self::ALL[$event];
        $settings = [];
        foreach ($condition['defaults'] as $name => $default) {
            $max = $name === 'count' ? self::MAX_COUNT : self::MAX_MINUTES;
            $value = self::number($given[$name] ?? $default);
            if ($value === null || $value > $max) {
                throw new BadRequestException("\"$name\" must be a whole number from 1 to $max.");
            }
            $settings[$name] = $value;
        }

        $about = $condition['about'];
        if ($about !== null && isset($given[$about]) && $given[$about] !== '') {
            $id = self::number($given[$about]);
            if ($id === null || !self::isThere($about, $id)) {
                throw new BadRequestException($about === 'app_id'
                    ? 'There is no key with this app_id.' : 'There is no API with this service_id.');
            }
            $settings[$about] = $id;
        }

        return $settings;
    }

    /** The settings of a stored rule. */
    public static function settings(string $event, mixed $stored): array
    {
        return array_filter(is_array($stored) ? $stored : [], fn ($v) => self::number($v) !== null)
            + self::ALL[$event]['defaults'];
    }

    /** Deleted keys count: their calls are still recognized. */
    private static function isThere(string $about, int $id): bool
    {
        if (DB::table($about === 'app_id' ? 'app' : 'service')->where('id', $id)->exists()) {
            return true;
        }

        return $about === 'app_id' && Schema::hasTable(self::OLD_KEYS)
            && DB::table(self::OLD_KEYS)->where('app_id', $id)->exists();
    }

    private static function number(mixed $value): ?int
    {
        $number = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;

        return $number === false || $number < 1 ? null : $number;
    }
}
