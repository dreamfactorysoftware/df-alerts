<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\Alerts\Models\AlertChannel;

/**
 * Times as messages write them, always with their zone: "2026-12-25 20:00 UTC", and in another zone
 * "2026-12-25 21:00 CET (20:00 UTC)", so that they can be compared with logs.
 */
final class Clock
{
    /** Stands in a text for the time of an event until the zone of the reader is known. */
    public const NOW = "\u{E000}";

    private function __construct(public readonly string $zone)
    {
    }

    /** In the zone of the channel (timezone in its settings), else in the one of the server. */
    public static function of(?AlertChannel $channel): self
    {
        $zone = $channel ? ((array) $channel->config)['timezone'] ?? null : null;

        return new self(self::isZone($zone) ? $zone : Place::timezone());
    }

    public static function isZone(mixed $zone): bool
    {
        return is_string($zone) && in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
    }

    public function at(int $time, bool $seconds = false): string
    {
        $format = $seconds ? 'H:i:s' : 'H:i';
        $local = (new \DateTimeImmutable("@$time"))->setTimezone(new \DateTimeZone($this->zone));
        if ($local->getOffset() === 0 && in_array($local->format('T'), ['UTC', 'Z'], true)) {
            return $local->format("Y-m-d $format") . ' UTC';
        }
        $zone = $local->format('T');
        if (!ctype_alpha($zone)) {
            $zone = 'UTC' . preg_replace('/^([+-])0?(\d+):00$/', '$1$2', $local->format('P'));
        }
        // The day in UTC is said only when it is another one.
        $utc = gmdate(gmdate('Y-m-d', $time) === $local->format('Y-m-d') ? $format : "Y-m-d $format", $time);

        return $local->format("Y-m-d $format") . " $zone ($utc UTC)";
    }
}
