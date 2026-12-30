<?php

namespace DreamFactory\Core\Alerts\Support;

use Illuminate\Support\Facades\DB;

/**
 * Which server a message comes from: its public address, its name and its time zone.
 *
 * An administrator enters the address in the admin interface, which keeps it in system/custom as
 * ui_server_address: {"origin": "https://api.example.org", "name": "Production", "timezone": "Europe/Berlin"}, name
 * and timezone being optional. APP_URL stands in for an address nobody entered, unless it leads to the server itself.
 */
final class Place
{
    private const RECORD = 'ui_server_address';
    private const MAX_NAME = 60;

    /** "https://api.example.org", or null while the address is not known. */
    public static function origin(): ?string
    {
        return self::originIn(self::record()['origin'] ?? null) ?? self::originIn(config('app.url'));
    }

    /** What the server is called: DF_ALERTS_INSTANCE, the name in the record, else its host. Null when not known. */
    public static function name(): ?string
    {
        foreach ([config('alerts.instance'), self::record()['name'] ?? null] as $given) {
            $name = is_string($given) ? trim(preg_replace('/[\s\p{C}]+/u', ' ', mb_scrub($given)) ?? '') : '';
            if ($name !== '') {
                return mb_strimwidth($name, 0, self::MAX_NAME, '…');
            }
        }
        $origin = self::origin();

        return $origin === null ? null : substr($origin, strpos($origin, '://') + 3);
    }

    /** The time zone for messages without one of their own. */
    public static function timezone(): string
    {
        foreach ([config('alerts.timezone'), self::record()['timezone'] ?? null, config('app.timezone')] as $zone) {
            if (Clock::isZone($zone)) {
                return $zone;
            }
        }

        return 'UTC';
    }

    private static function record(): array
    {
        try {
            $record = json_decode((string) DB::table('system_custom')->where('name', self::RECORD)->value('value'), true);
        } catch (\Throwable $e) {
            return [];
        }

        return is_array($record) ? $record : [];
    }

    /** Null when it is no address another computer could open. */
    private static function originIn(mixed $given): ?string
    {
        if (!is_string($given) || preg_match('/[\s\p{C}<>|"\\\\]/u', trim($given)) !== 0) {
            return null;
        }
        $parts = parse_url(trim($given)) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])
            || preg_match('/^(localhost|127(\.\d+){3}|\[::1\])$/', $host)
        ) {
            return null;
        }

        return "$scheme://$host" . (isset($parts['port']) ? ":{$parts['port']}" : '');
    }
}
