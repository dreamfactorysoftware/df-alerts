<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\Alerts\Models\AlertRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The APIs that are failing at this moment, and what a rule does about those that failed before it was
 * turned on: they are named in the answer to that request and not in a message. A message comes when such
 * an API has answered in between and fails again.
 */
final class Failing
{
    /** The mark of an API in the state of a rule: it failed when the rule was turned on. */
    public const KNOWN = 'known';
    /** It has answered since: the next failure is news. */
    public const ANSWERED = 'answered';

    private const DAYS = 7;
    private const MOST = 50;

    /** Keys the admin interface has for itself. */
    private const BUILT_IN = ['admin', 'api_docs', 'file_manager'];

    /**
     * Those whose last calls ended with a server error and none was answered since, and those that did not answer
     * when they were asked (Health).
     *
     * @return list<array{service_id: int, service: string, label: string, since: string, last_at: string, why: ?string, can_be_called: ?bool}>
     */
    public static function now(?int $only = null): array
    {
        if (!in_array(Conditions::FAILING, Conditions::available(), true)) {
            return [];
        }
        $now = Carbon::now()->getTimestamp();
        $apis = [];
        foreach (DB::table('service')->when($only, fn ($q, $id) => $q->where('id', $id))->get() as $api) {
            if (!($api->is_active ?? true)) {
                continue;
            }
            $apis[strtolower((string) $api->name)] = $api;
        }
        $log = fn () => DB::table(Conditions::REQUEST_LOG);
        $rows = $log()->where('outcome', 'failed')->where('status_code', '>=', 500)
            ->where('occurred_at', '>=', Carbon::createFromTimestamp($now - self::DAYS * 86400, date_default_timezone_get())->format('Y-m-d H:i:s'))
            ->when($only, fn ($q) => $q->whereIn('service_name', array_keys($apis)))
            ->groupBy('service_name')->orderByRaw('max(id) desc')->limit(200)->selectRaw('service_name, max(id) as last_id')->get();
        $found = [];
        foreach ($rows as $row) {
            $api = $apis[strtolower((string) $row->service_name)] ?? null;
            if ($api === null || count($found) >= self::MOST) {
                continue;
            }
            $since = self::since((string) $api->name, (int) $row->last_id);
            if ($since !== null) {
                $found[(int) $api->id] = ['since' => $since, 'last' => self::time($log()->where('id', $row->last_id)->value('occurred_at')), 'why' => null];
            }
        }
        $ids = array_column($apis, 'id');
        foreach (Health::isOn() && State::exists() ? Health::failing($now) : [] as $id => $api) {
            if (in_array($id, $ids)) {
                $found[$id] = ['since' => min($api['since'], $found[$id]['since'] ?? PHP_INT_MAX), 'last' => max($api['seen'], $found[$id]['last'] ?? 0), 'why' => $api['why']];
            }
        }
        $names = array_column($apis, null, 'id');
        $list = [];
        foreach ($found as $id => $of) {
            $who = self::whoCanCall($id);
            $list[] = [
                'service_id' => $id, 'service' => (string) $names[$id]->name, 'label' => (string) ($names[$id]->label ?? ''),
                'since' => State::text($of['since']), 'last_at' => State::text($of['last']), 'why' => $of['why'],
                'can_be_called' => $who === null ? null : $who['keys'] + $who['people'] > 0,
            ];
        }
        usort($list, fn (array $a, array $b) => $a['since'] <=> $b['since']);

        return $list;
    }

    /**
     * The time of the first call that failed after the last one that was answered; null when a call was answered after
     * $lastId, the last one that failed.
     */
    private static function since(string $name, int $lastId): ?int
    {
        $log = fn () => DB::table(Conditions::REQUEST_LOG)->where('service_name', strtolower($name));
        if ($log()->where('outcome', 'ok')->where('id', '>', $lastId)->exists()) {
            return null;
        }

        return self::time($log()->where('id', '>', (int) $log()->where('outcome', 'ok')->max('id'))
            ->where('outcome', 'failed')->where('status_code', '>=', 500)->orderBy('id')->value('occurred_at'));
    }

    /**
     * These rules have just been turned on: what fails already is noted for them.
     *
     * @param iterable<AlertRule> $rules
     * @return list<array>|null see now(); null when none of them is about failing APIs
     */
    public static function known(iterable $rules): ?array
    {
        $found = null;
        try {
            foreach ($rules as $rule) {
                if ($rule->event_pattern !== Conditions::FAILING || !$rule->is_active || !State::exists()) {
                    continue;
                }
                $now = Carbon::now()->getTimestamp();
                $only = isset($rule->conditions['service_id']) ? (int) $rule->conditions['service_id'] : null;
                foreach ($failing = self::now($only) as $api) {
                    State::save((int) $rule->id, "api:{$api['service_id']}", ['what' => self::KNOWN, 'last_id' => 0, 'fired' => $now, 'seen' => $now]);
                }
                $found = array_merge($found ?? [], $failing);
            }
        } catch (\Throwable $e) {
            // The rule is stored; it tells about these as about any other.
            Log::warning('[df-alerts] failing APIs not noted: ' . get_class($e));
        }

        return $found === null ? null : array_values(array_column($found, null, 'service_id'));
    }

    /**
     * What is failing at this moment, with the rules that are on and about it: `rule_ids`, and of these `known_for`, the
     * ones no message comes for until the API has answered once, since it failed already when they were turned on.
     *
     * @return list<array> see now()
     */
    public static function forRules(): array
    {
        $rules = AlertRule::query()->join('alert_channels as c', 'c.id', '=', 'alert_rules.channel_id')->where('c.is_active', true)
            ->where('alert_rules.is_active', true)->where('alert_rules.event_pattern', Conditions::FAILING)->orderBy('alert_rules.id')->get(['alert_rules.*']);
        $states = [];
        foreach ($rules as $rule) {
            $states[(int) $rule->id] = State::exists() ? State::of((int) $rule->id) : [];
        }

        return array_map(function (array $api) use ($rules, $states) {
            $on = $known = [];
            foreach ($rules as $rule) {
                if (!in_array((int) ($rule->conditions['service_id'] ?? $api['service_id']), [$api['service_id']], true)) {
                    continue;
                }
                $on[] = (int) $rule->id;
                if (($states[(int) $rule->id]["api:{$api['service_id']}"]['what'] ?? null) === self::KNOWN) {
                    $known[] = (int) $rule->id;
                }
            }

            return $api + ['rule_ids' => $on, 'known_for' => $known];
        }, self::now());
    }

    /** When an API that failed as the rule was turned on answered for the first time since; null when it did not. */
    public static function answeredAt(int $id, string $name, int $marked): ?int
    {
        $health = State::apis()[$id] ?? null;
        $asked = $health !== null && $health['times'] === 0 && $health['why'] === null && $health['seen'] > $marked ? $health['seen'] : null;
        $called = self::time(DB::table(Conditions::REQUEST_LOG)->where('service_name', strtolower($name))->where('outcome', 'ok')
            ->where('occurred_at', '>=', Carbon::createFromTimestamp($marked, date_default_timezone_get())->format('Y-m-d H:i:s'))->min('occurred_at'));

        return $asked === null || $called === null ? $asked ?? $called : min($asked, $called);
    }

    /**
     * Keys, and people with a role of their own, whose role has this API. Null when that cannot be read.
     *
     * @return array{keys: int, people: int, names: string[]}|null the names of the first three keys
     */
    public static function whoCanCall(int $id): ?array
    {
        try {
            $roles = DB::table('role_service_access as a')->join('role as r', 'r.id', '=', 'a.role_id')
                ->where('r.is_active', true)->where('a.verb_mask', '>', 0)
                ->where(fn ($q) => $q->where('a.service_id', $id)->orWhereNull('a.service_id'))
                ->distinct()->pluck('r.id')->all();
            $keys = $people = 0;
            $names = [];
            foreach (array_chunk($roles, 500) as $some) {
                $of = fn () => DB::table('app')->whereIn('role_id', $some)->where('is_active', true)->whereNotIn('name', self::BUILT_IN);
                $keys += $of()->count();
                $names = array_merge($names, $of()->orderBy('name')->limit(3)->pluck('name')->all());
                $people += DB::table('user_to_app_to_role as p')->join('user as u', 'u.id', '=', 'p.user_id')
                    ->whereIn('p.role_id', $some)->where('u.is_active', true)->distinct()->count('u.id');
            }

            return ['keys' => $keys, 'people' => $people, 'names' => array_slice($names, 0, 3)];
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function time(mixed $value): ?int
    {
        return $value === null ? null : Carbon::parse($value)->getTimestamp();
    }
}
