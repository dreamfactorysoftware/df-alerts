<?php

namespace DreamFactory\Core\Alerts\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the package remembers between two runs (alert_state). All times are UTC.
 *
 * Rows of rule 0 belong to the package: "checked" holds the time up to which
 * the logs were looked at, "seeded" that the default records were created and
 * "told:..." what an address was told, and by which rule (see Told). "asking"
 * and "api:..." belong to the APIs that were asked (see Health). Rows of a rule
 * hold what it has found: when it told it, and when it was last seen.
 */
final class State
{
    public const TABLE = 'alert_state';

    /** Of a rule: something could not be told. fired = look from there, seen = not before, last_id = tries. */
    public const RETRY = 'retry';

    private const CHECKED = 'checked';
    private const SEEDED = 'seeded';
    private const TOLD = 'told:';
    private const ASKING = 'asking';
    private const API = 'api:';

    /** A run that did not finish hands over to the next one after this time. */
    private const BUSY_SECONDS = 300;

    /** Long after the quiet hour, so an entry is never missed. */
    private const KEEP_SECONDS = 2 * 86400;

    public static function exists(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * Starts a run. Returns the time up to which the logs were looked at, or
     * null while another run, here or on another server, is at work.
     */
    public static function begin(int $now): ?int
    {
        if (!self::package(self::CHECKED)->exists()) {
            self::add(0, self::CHECKED, ['seen_at' => self::text($now - 60)]);
        }
        // One statement decides who goes on, whatever cache the server uses.
        $mine = self::package(self::CHECKED)
            ->where(fn ($q) => $q->whereNull('busy_until')->orWhere('busy_until', '<', self::text($now)))
            ->update(['busy_until' => self::text($now + self::BUSY_SECONDS)]);

        return $mine ? self::time(self::package(self::CHECKED)->value('seen_at')) ?? $now - 60 : null;
    }

    /** Keeps the claim while a run with many rules or slow receivers goes on. */
    public static function stillBusy(int $now): void
    {
        self::package(self::CHECKED)->update(['busy_until' => self::text($now + self::BUSY_SECONDS)]);
    }

    /** Ends a run. Without $checked the next run looks at the same time again. */
    public static function end(?int $checked): void
    {
        self::package(self::CHECKED)->update(
            ['busy_until' => null] + ($checked === null ? [] : ['seen_at' => self::text($checked)])
        );
    }

    public static function checkedAt(): ?string
    {
        $at = self::exists() ? self::time(self::package(self::CHECKED)->value('seen_at')) : null;

        return $at === null ? null : self::text($at);
    }

    public static function isSeeded(): bool
    {
        return self::package(self::SEEDED)->exists();
    }

    public static function seeded(): void
    {
        self::add(0, self::SEEDED, ['seen_at' => self::text(time())]);
    }

    /** @return array<string, array{what: ?string, last_id: int, fired: int, seen: int}> by subject */
    public static function of(int $ruleId): array
    {
        $states = [];
        foreach (DB::table(self::TABLE)->where('rule_id', $ruleId)->get() as $row) {
            $states[$row->subject] = [
                'what'    => $row->what,
                'last_id' => (int) $row->last_id,
                'fired'   => self::time($row->fired_at) ?? 0,
                'seen'    => self::time($row->seen_at) ?? 0,
            ];
        }

        return $states;
    }

    public static function save(int $ruleId, string $subject, array $state): void
    {
        $values = [
            'what'     => $state['what'] ?? null,
            'last_id'  => $state['last_id'] ?? null,
            'fired_at' => self::text($state['fired']),
            'seen_at'  => self::text($state['seen']),
        ];
        $row = DB::table(self::TABLE)->where('rule_id', $ruleId)->where('subject', $subject);
        if ($row->exists()) {
            $row->update($values);
        } else {
            self::add($ruleId, $subject, $values);
        }
    }

    public static function drop(int $ruleId, string $subject): void
    {
        DB::table(self::TABLE)->where('rule_id', $ruleId)->where('subject', $subject)->delete();
    }

    /** What these rules could not tell is tried again in the next run, for example because the address was corrected. */
    public static function retryNow(array $ruleIds): void
    {
        if ($ruleIds && self::exists()) {
            DB::table(self::TABLE)->whereIn('rule_id', $ruleIds)->where('subject', self::RETRY)
                ->update(['seen_at' => self::text(Carbon::now()->getTimestamp())]);
        }
    }

    /** The rule is gone, or is about something else now: what it told does not count for others any more. */
    public static function forget(int $ruleId): void
    {
        if ($ruleId > 0 && self::exists()) {
            DB::table(self::TABLE)->where('rule_id', $ruleId)->delete();
            self::allTold()->where('what', (string) $ruleId)->delete();
        }
    }

    /**
     * @param string[] $keys
     * @return array<string, array{rule: int, rank: int, fired: int, seen: int}> by key
     */
    public static function told(array $keys): array
    {
        $found = [];
        foreach (array_chunk($keys, 500) as $some) {
            $rows = DB::table(self::TABLE)->where('rule_id', 0)
                ->whereIn('subject', array_map(fn ($key) => self::TOLD . $key, $some))->get();
            foreach ($rows as $row) {
                $found[substr($row->subject, strlen(self::TOLD))] = [
                    'rule'  => (int) $row->what,
                    'rank'  => (int) $row->last_id,
                    'fired' => self::time($row->fired_at) ?? 0,
                    'seen'  => self::time($row->seen_at) ?? 0,
                ];
            }
        }

        return $found;
    }

    /** @param array<string, array{rule: int, rank: int, fired: int, seen: int}> $told by key */
    public static function saveTold(array $told): void
    {
        $rows = [];
        foreach ($told as $key => $of) {
            $rows[] = [
                'rule_id'  => 0,
                'subject'  => self::TOLD . $key,
                'what'     => (string) $of['rule'],
                'last_id'  => $of['rank'],
                'fired_at' => self::text($of['fired']),
                'seen_at'  => self::text($of['seen']),
            ];
        }
        foreach (array_chunk($rows, 200) as $some) {
            DB::transaction(function () use ($some) {
                DB::table(self::TABLE)->where('rule_id', 0)->whereIn('subject', array_column($some, 'subject'))->delete();
                DB::table(self::TABLE)->insert($some);
            });
        }
    }

    /**
     * One process at a time asks the APIs. True for the one that may go on.
     *
     * @param bool $mine the caller has it already and needs more time
     */
    public static function claimAsking(int $now, int $seconds, bool $mine = false): bool
    {
        if (!$mine && !self::package(self::ASKING)->exists()) {
            self::add(0, self::ASKING, []);
        }

        return (bool) self::package(self::ASKING)
            ->when(!$mine, fn ($q) => $q->where(
                fn ($q) => $q->whereNull('busy_until')->orWhere('busy_until', '<', self::text($now))
            ))
            ->update(['busy_until' => self::text($now + $seconds)]);
    }

    public static function endAsking(): void
    {
        self::package(self::ASKING)->update(['busy_until' => null]);
    }

    /**
     * What came of asking the APIs: why there was no answer (null when there
     * was one), how often in a row, since when, when it was asked last, and
     * until when it may take while it is being asked.
     *
     * @return array<int, array{why: ?string, times: int, since: int, seen: int, until: ?int}> by id
     */
    public static function apis(): array
    {
        $found = [];
        foreach (self::allApis()->get() as $row) {
            $found[(int) substr($row->subject, strlen(self::API))] = [
                'why'   => $row->what,
                'times' => (int) $row->last_id,
                'since' => self::time($row->fired_at) ?? 0,
                'seen'  => self::time($row->seen_at) ?? 0,
                'until' => self::time($row->busy_until),
            ];
        }

        return $found;
    }

    /** @param array<string, mixed> $values columns */
    public static function saveApi(int $id, array $values): void
    {
        $row = self::package(self::API . $id);
        if ($row->exists()) {
            $row->update($values);
        } else {
            self::add(0, self::API . $id, $values);
        }
    }

    private static function allApis()
    {
        return DB::table(self::TABLE)->where('rule_id', 0)->where('subject', 'like', self::API . '%');
    }

    private static function allTold()
    {
        return DB::table(self::TABLE)->where('rule_id', 0)->where('subject', 'like', self::TOLD . '%');
    }

    public static function prune(int $now): void
    {
        DB::table(self::TABLE)->where('rule_id', '>', 0)
            ->where('seen_at', '<', self::text($now - self::KEEP_SECONDS))->delete();
        self::allTold()->where('seen_at', '<', self::text($now - self::KEEP_SECONDS))->delete();
        self::allApis()->where('seen_at', '<', self::text($now - self::KEEP_SECONDS))->delete();
    }

    public static function text(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }

    private static function time($value): ?int
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->getTimestamp();
    }

    private static function package(string $subject)
    {
        return DB::table(self::TABLE)->where('rule_id', 0)->where('subject', $subject);
    }

    private static function add(int $ruleId, string $subject, array $values): void
    {
        try {
            DB::table(self::TABLE)->insert(['rule_id' => $ruleId, 'subject' => $subject] + $values);
        } catch (QueryException $e) {
            // Another server was faster.
            if (!DB::table(self::TABLE)->where('rule_id', $ruleId)->where('subject', $subject)->exists()) {
                throw $e;
            }
        }
    }
}
