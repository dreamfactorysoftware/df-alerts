<?php

namespace DreamFactory\Core\Alerts\Support;

use Illuminate\Support\Carbon;

/**
 * What the server says about itself (system/health of df-system), for the rules
 * that tell when it has a problem: the cache, disk space, the system database
 * and the scheduler.
 *
 * The minute check runs with the scheduler and reads its rules from the system
 * database. While one of these two is down it cannot tell anything, so a time
 * without scheduled runs is told as soon as it is over.
 */
final class ServerHealth
{
    private const CHECKS = 'DreamFactory\Core\System\Components\HealthChecks';

    private const NAMES = [
        'database'  => 'System database',
        'cache'     => 'Cache',
        'disk'      => 'Disk space',
        'scheduler' => 'Scheduler',
    ];

    /** Replaces the checks in tests: fn (): array as HealthChecks::run() returns it */
    public static ?\Closure $read = null;

    public static function isThere(): bool
    {
        return self::$read !== null || class_exists(self::CHECKS);
    }

    /**
     * The problems there are now, and a time without scheduled runs that ended at or after $from.
     *
     * @return array<string, array{name: string, line: string, at: int, gone: bool}> by check
     */
    public static function problems(int $now, int $from): array
    {
        $checks = self::read();
        if (array_filter($checks, self::isWrong(...))) {
            // One answer that did not come is no news yet.
            $again = self::read();
            $checks = array_filter($checks, fn (array $c, string $name) => !self::isWrong($c) || self::isWrong($again[$name] ?? $c), ARRAY_FILTER_USE_BOTH);
        }
        $found = [];
        foreach ($checks as $name => $check) {
            $shown = self::NAMES[$name] ?? $name;
            if (self::isWrong($check)) {
                $found[$name] = ['name' => $shown, 'at' => $now, 'gone' => false,
                    'line' => trim("$shown: " . rtrim((string) ($check['detail'] ?? 'has a problem.')) . ' ' . ($check['consequence'] ?? ''))];
            } elseif (is_array($check['gone'] ?? null)) {
                $to = Carbon::parse((string) $check['gone']['to'], 'UTC')->getTimestamp();
                if ($to >= $from) {
                    $found[$name] = ['name' => $shown, 'at' => $to, 'gone' => true,
                        'line' => "$shown: " . $check['gone']['detail'] . ' Alerts that read the logs come late.'];
                }
            }
        }

        return $found;
    }

    private static function isWrong(array $check): bool
    {
        return ($check['ok'] ?? null) === false;
    }

    /** @return array<string, array> by name */
    private static function read(): array
    {
        $answer = self::$read ? (self::$read)() : (self::CHECKS)::run();

        return array_column((array) ($answer['checks'] ?? []), null, 'name');
    }
}
