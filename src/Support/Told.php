<?php

namespace DreamFactory\Core\Alerts\Support;

/**
 * Which address has been told what, so that several rules or channels with the
 * same address make one message.
 *
 * An address is one e-mail address, one webhook URL or one PagerDuty
 * integration. For an event this is remembered while its rules are gone
 * through; the minute check also remembers it between two runs (Support\State).
 *
 * A finding is [subject, fired, seen]: what it is about, when it became news
 * and when it was last seen. It counts as told when the same address was told
 * the same within an hour, with at least the same severity.
 */
final class Told
{
    private const RANKS = ['critical' => 3, 'error' => 2, 'warning' => 1];

    /** @var array<string, array{rule: int, rank: int, fired: int, seen: int}|null> null when not told */
    private array $told = [];

    /** @var array<string, Delivery> */
    private array $failed = [];

    public function __construct(private readonly bool $kept = false)
    {
    }

    /** The more severe rule speaks first, then the one that is about everything. */
    public static function inOrder(iterable $rules): array
    {
        $rules = collect($rules)->all();
        usort($rules, fn ($a, $b) => [self::rank($b->severity), self::isLimited($a), $a->id]
            <=> [self::rank($a->severity), self::isLimited($b), $b->id]);

        return $rules;
    }

    public static function rank(mixed $severity): int
    {
        return self::RANKS[strtolower((string) $severity)] ?? 0;
    }

    private static function isLimited(object $rule): bool
    {
        return isset($rule->conditions['app_id']) || isset($rule->conditions['service_id']);
    }

    /**
     * The addresses of a channel; for e-mail each recipient is one.
     *
     * @return array<string, array> the settings to reach just that address
     */
    public static function addresses(string $type, array $config): array
    {
        if ($type === 'email') {
            $found = [];
            foreach ((array) ($config['recipients'] ?? []) as $recipient) {
                $found['mail:' . strtolower((string) $recipient)] = ['recipients' => [$recipient]] + $config;
            }

            return $found;
        }
        if ($type === 'pagerduty' && !empty($config['routing_key'])) {
            return ['pagerduty:' . $config['routing_key'] => $config];
        }
        $url = $config['url'] ?? null;

        // Teams takes another format than the others.
        return [($type === 'teams' ? 'teams:' : 'url:') . (is_string($url) ? trim($url) : json_encode($url)) => $config];
    }

    /**
     * What each address has not been told yet.
     *
     * @param string[] $addresses
     * @return array{0: array<string, array>, 1: int[]} findings by address, and the rules that told the others
     */
    public function untold(array $addresses, string $event, array $findings, int $rank): array
    {
        $keys = [];
        foreach ($addresses as $address) {
            foreach ($findings as $i => $finding) {
                $keys[$address][$i] = self::key($address, $event, $finding['subject']);
            }
        }
        if ($this->kept) {
            $unread = array_diff(array_merge(...array_values(array_map('array_values', $keys))), array_keys($this->told));
            $this->told += State::told($unread) + array_fill_keys($unread, null);
        }

        $left = array_fill_keys($addresses, []);
        $rules = [];
        foreach ($keys as $address => $of) {
            foreach ($of as $i => $key) {
                $told = $this->told[$key] ?? null;
                if ($told && $told['rank'] >= $rank && $findings[$i]['fired'] - $told['seen'] < Check::QUIET_SECONDS) {
                    $rules[$told['rule']] = $told['rule'];
                } else {
                    $left[$address][] = $findings[$i];
                }
            }
        }

        return [$left, array_values($rules)];
    }

    /** @param string[] $addresses */
    public function note(array $addresses, string $event, array $findings, int $rule, int $rank): void
    {
        $new = [];
        foreach ($addresses as $address) {
            foreach ($findings as $finding) {
                $new[self::key($address, $event, $finding['subject'])]
                    = ['rule' => $rule, 'rank' => $rank, 'fired' => $finding['fired'], 'seen' => $finding['seen']];
            }
        }
        $this->told = $new + $this->told;
        if ($this->kept) {
            State::saveTold($new);
        }
    }

    /** What went wrong when all of these were tried before in the same way: they are not tried again at once. */
    public function failure(string $event, string $type, array $addresses, array $config): ?Delivery
    {
        $found = null;
        foreach ($addresses as $address) {
            $found = $this->failed[self::way($event, $type, $address, $config)] ?? null;
            if ($found === null) {
                return null;
            }
        }

        return $found;
    }

    public function noteFailure(string $event, string $type, array $addresses, array $config, Delivery $result): void
    {
        foreach ($addresses as $address) {
            $this->failed[self::way($event, $type, $address, $config)] = $result;
        }
    }

    private static function key(string $address, string $event, string $subject): string
    {
        return sha1(serialize([$address, $event, $subject]));
    }

    /** The same recipient can be reached through another email service. */
    private static function way(string $event, string $type, string $address, array $config): string
    {
        return serialize([$event, $type, $address, $config['service_id'] ?? null, $config['from'] ?? null]);
    }
}
