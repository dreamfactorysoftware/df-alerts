<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\Alerts\Handlers\AlertEventHandler;
use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Evaluates the rules that watch the request log, the change log and the server itself. The
 * scheduler starts it every minute (alerts:check).
 *
 * Each run looks at the time since the last one, so minutes in which the
 * scheduler did not run are caught up on, up to a day. It also looks again at
 * the last two minutes before that, for entries that were still being written;
 * what a rule has told is remembered, so nothing is told twice.
 *
 * A rule tells once about a key or an API, and again after that has been quiet
 * for an hour. Everything one rule finds in one run goes into one message, and
 * an address hears of it once, also when several rules send there (see Told).
 *
 * A message that could not be delivered is not told: the rule looks at the same
 * time again after 1, 2, 4 ... minutes, at most an hour apart.
 */
final class Check
{
    public const QUIET_SECONDS = 3600;

    private const MAX_CATCH_UP = 86400;
    private const LOOK_BACK = 120;
    private const MAX_LINES = 10;
    private const MAX_CHANGES = 5000;

    /** Reasons of the request log for a key that was stopped, and for one that was replaced or deleted. */
    private const STOPPED = 'key_off';
    private const OLD = 'old_key';

    /** Why a working key is refused, in words. Reasons that are about a person's session are left out. */
    private const REFUSALS = [
        'not_allowed' => 'its role does not allow it',
        'role_off'    => 'its role is off',
        'no_role'     => 'it has no role',
        'bad_login'   => 'the login sent with it is wrong',
        'other'       => 'the API refused it',
    ];

    /** Keys of the interfaces that come with the server; they are not handed out to anybody. */
    private const BUILT_IN = ['admin', 'api_docs', 'file_manager'];

    /** @var array<int, int> first id of the request log by time */
    private array $floors = [];

    /** @var array<string, int>|null ids of the APIs by name */
    private ?array $services = null;

    /** @var array<int, array|null> who can call an API, see Failing::whoCanCall() */
    private array $who = [];

    /** Whether the request log keeps the address of the caller. */
    private ?bool $addresses = null;

    /** @var array<int, true> keys whose last call was made by a deleted one with the same number */
    private array $givenAgain = [];

    /** Which address was told what, in this run and the ones before. */
    private readonly Told $told;

    /** Times in the zone of the channel the present rule sends to. */
    private Clock $clock;

    private function __construct(private readonly int $now, private readonly int $since)
    {
        $this->told = new Told(true);
    }

    /**
     * Whether there is anything to do. When not, only the time is noted, so a
     * rule that is added or switched on later starts from there.
     */
    public static function isDue(): bool
    {
        try {
            if (!State::exists()) {
                return false;
            }
            if (config('alerts.enabled', true) && self::rules()->exists()) {
                return true;
            }
            $now = Carbon::now()->getTimestamp();
            if (State::begin($now) !== null) {
                State::end($now);
            }
        } catch (\Throwable $e) {
            Log::warning('[df-alerts] check not started: ' . get_class($e));
        }

        return false;
    }

    /** @return int|null messages sent, or null when nothing was checked */
    public static function run(): ?int
    {
        if (!config('alerts.enabled', true) || !State::exists()) {
            return null;
        }
        $now = Carbon::now()->getTimestamp();
        $last = State::begin($now);
        if ($last === null) {
            return null;
        }

        $done = false;
        $count = 0;
        try {
            // A clock that was set back must not hold the checks up.
            $check = new self($now, min($now, max($last, $now - self::MAX_CATCH_UP)));
            $available = Conditions::available();
            $done = true;
            foreach (Told::inOrder(self::rules()->get()) as $rule) {
                if (!in_array($rule->event_pattern, $available, true)) {
                    continue;
                }
                State::stillBusy(Carbon::now()->getTimestamp());
                try {
                    $count += $check->evaluate($rule) ? 1 : 0;
                } catch (\Throwable $e) {
                    Log::warning("[df-alerts] rule {$rule->id} not checked: " . get_class($e));
                    // Looked at again later, without holding up the others.
                    $check->postpone($rule, State::of((int) $rule->id)[State::RETRY] ?? null);
                }
            }
            State::prune($now);
        } finally {
            State::end($done ? $now : null);
        }

        return $count;
    }

    private static function rules()
    {
        return AlertRule::where('is_active', true)->whereIn('event_pattern', Conditions::names());
    }

    private function evaluate(AlertRule $rule): bool
    {
        $event = $rule->event_pattern;
        $settings = Conditions::settings($event, $rule->conditions);
        $this->clock = Clock::of(AlertChannel::find($rule->channel_id));
        $states = State::of((int) $rule->id);
        $retry = $states[State::RETRY] ?? null;
        if ($retry && $this->now < $retry['seen']) {
            return false;
        }
        unset($states[State::RETRY]);
        $known = $states;
        // What happened before the rule was made is not news.
        $from = max($this->sinceOf($retry) - self::LOOK_BACK, $rule->created_at?->getTimestamp() ?? 0);

        $found = match ($event) {
            Conditions::STOPPED_CALLED => $this->stoppedCalled($settings, $from, $states),
            Conditions::REFUSED        => $this->refused($settings, $from, $states),
            Conditions::FAILING        => $this->failing($settings, $from, $states),
            Conditions::CHANGED        => $this->changed($settings, $from, $states),
            Conditions::SERVER         => $this->server($from, $states),
        };
        $status = $found['findings'] ? $this->tell($rule, $event, $found, $states) : null;
        if ($status === 'failed') {
            $this->postpone($rule, $retry);

            return false;
        }
        foreach ($states as $subject => $state) {
            if ($state !== ($known[$subject] ?? null)) {
                State::save((int) $rule->id, $subject, $state);
            }
        }
        if ($retry) {
            State::drop((int) $rule->id, State::RETRY);
        }

        return $status === 'sent';
    }

    /** The time from which a rule has to look: earlier than the others when it could not tell something. */
    private function sinceOf(?array $retry): int
    {
        return $retry ? max(min($this->since, $retry['fired']), $this->now - self::MAX_CATCH_UP) : $this->since;
    }

    private function postpone(AlertRule $rule, ?array $retry): void
    {
        $tries = ($retry['last_id'] ?? 0) + 1;
        State::save((int) $rule->id, State::RETRY, [
            'last_id' => $tries,
            'fired'   => $this->sinceOf($retry),
            // A few seconds less, because the scheduler does not start on the second.
            'seen'    => $this->now + 60 * min(60, 2 ** min(6, $tries - 1)) - 10,
        ]);
    }

    /** @return string how the delivery went, see AlertEventHandler::deliver() */
    private function tell(AlertRule $rule, string $event, array $found, array $states): string
    {
        $findings = array_map(fn (array $f) => $f + [
            'subject' => $f['about'],
            'fired'   => $states[$f['about']]['fired'],
            'seen'    => $states[$f['about']]['seen'],
        ], $found['findings']);
        $names = array_column($findings, 'name', 'id');
        $ids = array_keys($names);

        return (new AlertEventHandler())->deliver($rule, $event, $findings, function (array $some) use ($rule, $event, $found) {
            $links = $this->links($found['field'], array_column(array_slice($some, 0, self::MAX_LINES), 'id'), array_column(array_filter($some, fn (array $f) => $f['given_again'] ?? false), 'id'));
            $names = array_column($some, 'name', 'id');
            // How the interface calls it, where that is another word than the name in the address.
            $labels = array_filter(array_column($some, 'label', 'id'), 'strlen');
            $about = array_unique(array_column($some, 'about'));
            sort($about);
            $lines = $details = $linked = [];
            foreach (array_slice($some, 0, self::MAX_LINES) as $i => $finding) {
                $lines[] = $details[] = $finding['line'];
                // One link for each key or API, after the last line about it.
                $later = array_column(array_slice($some, $i + 1, self::MAX_LINES - $i - 1), 'id');
                if (isset($links[$finding['id']]) && !in_array($finding['id'], $later, true)) {
                    $lines[] = $linked[] = $links[$finding['id']];
                }
            }
            $more = count($some) - self::MAX_LINES;
            if ($more > 0) {
                $lines[] = $details[] = "and $more more";
            }
            $lines[] = $next = Next::afterCheck($event, $some);

            return [Message::plain(
                count($names) === 1 ? $found['one']($labels[array_key_first($names)] ?? reset($names), $some) : $found['many'](count($names)),
                $lines,
                (string) $rule->severity,
                "df-alerts:{$rule->id}:" . sha1(implode('|', $about))
            ), [
                'event'   => $found['what'],
                'entity'  => implode(', ', array_slice($names, 0, self::MAX_LINES)),
                'detail'  => implode('; ', $details),
                'actor'   => implode(', ', array_unique(array_filter(array_column($some, 'who'), 'strlen'))),
                'time'    => State::text($this->now) . ' UTC',
                'local_time' => $this->clock->at($this->now),
                'instance' => (string) Place::name(),
                'label'   => implode(', ', array_slice(array_map(
                    fn ($name, $id) => $labels[$id] ?? $name,
                    $names,
                    array_keys($names)
                ), 0, self::MAX_LINES)),
                'address' => implode(', ', array_unique(array_filter(array_column($some, 'address'), 'strlen'))),
                'link'    => $linked[0] ?? '',
                'next'    => $next,
            ]];
        }, [
            $found['field'] => implode(', ', array_slice($names, 0, self::MAX_LINES)),
        ] + ($found['field'] === 'check' ? [] : [
            $found['field'] === 'service' ? 'service_ids' : 'app_ids' => array_slice($ids, 0, 100),
        ]), $this->told);
    }

    /**
     * @param int[] $deleted keys that were deleted and whose number another one has now
     * @return array<int, string> by id; empty while the address of this server is not known
     */
    private function links(string $field, array $ids, array $deleted = []): array
    {
        $links = Links::make();
        if ($links === null) {
            return [];
        }

        return match ($field) {
            'service' => $links->apis($ids),
            // One page about all of them, after the last line.
            'check'   => $ids ? [end($ids) => $links->server()] : [],
            default   => $links->keys($ids, $deleted),
        };
    }

    // ---- key.stopped_called ------------------------------------------------

    private function stoppedCalled(array $settings, int $from, array &$states): array
    {
        $calls = $this->refusals($from, [self::STOPPED, self::OLD], $settings['app_id'] ?? null);
        $told = [];
        foreach ($calls as $app => $times) {
            foreach ($times as $time => $seen) {
                if (self::isNews($states, "app:$app", $time)) {
                    $told[$app] = ['calls' => 0, 'last_id' => 0];
                }
                if (isset($told[$app])) {
                    $told[$app]['calls'] += $seen['calls'];
                    $told[$app]['last_id'] = max($told[$app]['last_id'], $seen['last_id']);
                }
            }
        }

        $last = $this->lastCalls($told);
        $names = $this->keyNames(array_keys($told), $last);
        $findings = [];
        foreach ($told as $app => $of) {
            $old = $last[$app]->reason === self::OLD;
            // Calls with a key that is gone are recorded once a minute.
            $calls = ($old ? 'at least ' : '') . self::count($of['calls'], 'call');
            $findings[] = self::finding("app:$app", $app, $names[$app], "\"{$names[$app]}\" ("
                . ($old ? 'replaced or deleted' : 'stopped') . "): $calls refused, the last "
                . $this->describe($last[$app]) . '.', $last[$app]) + ['old' => $old, 'given_again' => isset($this->givenAgain[$app])];
        }

        return self::found(
            $findings,
            'Stopped or replaced key used',
            fn (string $name, array $some) => end($some)['old'] ? "A replaced or deleted key of \"$name\" is still used" : "The stopped key \"$name\" is still used",
            fn (int $n) => "$n keys that were stopped or replaced are still used"
        );
    }

    // ---- key.refused_repeatedly --------------------------------------------

    private function refused(array $settings, int $from, array &$states): array
    {
        ['count' => $count, 'minutes' => $minutes] = $settings;
        $ticks = $this->ticks($from);
        $calls = $this->refusals($ticks[0] - $minutes * 60, array_keys(self::REFUSALS), $settings['app_id'] ?? null);
        if (!isset($settings['app_id']) && $calls) {
            $builtIn = DB::table('app')->whereIn('name', self::BUILT_IN)->pluck('id')->all();
            $calls = array_diff_key($calls, array_flip($builtIn));
        }
        $told = [];
        foreach ($calls as $app => $times) {
            foreach (self::windows($times, $ticks, $minutes * 60) as $tick => $window) {
                if ($window['calls'] >= $count && self::isNews($states, "app:$app", $tick)) {
                    $told[$app] = $window;
                }
            }
        }

        $last = $this->lastCalls($told);
        $names = $this->keyNames(array_keys($told), $last);
        $findings = [];
        foreach ($told as $app => $of) {
            $findings[] = self::finding("app:$app", $app, $names[$app], "\"{$names[$app]}\": " . self::count($of['calls'], 'call') . ' refused within '
                . self::count($minutes, 'minute') . ', the last ' . $this->describe($last[$app])
                . ': ' . (self::REFUSALS[$last[$app]->reason] ?? 'refused') . '.', $last[$app])
                + ['given_again' => isset($this->givenAgain[$app]), 'reason' => $last[$app]->reason];
        }

        return self::found(
            $findings,
            'Key refused repeatedly',
            fn (string $name) => "The key \"$name\" is refused repeatedly",
            fn (int $n) => "$n keys are refused repeatedly"
        );
    }

    // ---- api.failing -------------------------------------------------------

    private function failing(array $settings, int $from, array &$states): array
    {
        ['count' => $count, 'minutes' => $minutes] = $settings;
        $ticks = $this->ticks($from);
        $begin = $ticks[0] - $minutes * 60;
        // Only APIs that exist: a path can hold any name.
        $apis = DB::table('service')
            ->when($settings['service_id'] ?? null, fn ($q, $id) => $q->where('id', $id))->get();
        $names = $apis->pluck('name', 'id')->all();
        $labels = $apis->pluck('label', 'id')->map(fn ($label) => self::name((string) $label))->all();
        $ids = array_change_key_case(array_flip($names));

        // One that failed when the rule was turned on and has answered since is like any other from now on.
        foreach ($states as $subject => $state) {
            $id = (int) substr($subject, strlen('api:'));
            if ($state['what'] === Failing::KNOWN && isset($names[$id]) && ($at = Failing::answeredAt($id, $names[$id], $state['fired'])) !== null) {
                $states[$subject] = ['what' => Failing::ANSWERED, 'last_id' => 0, 'fired' => $at, 'seen' => $at];
            }
        }

        $failures = [];
        foreach ($this->times($begin, 'service_name', fn ($q) => $q->where('outcome', 'failed')
            // 4xx is about the call: a field or record that is not there, a filter that cannot be read.
            ->where('status_code', '>=', 500)
            ->when(isset($settings['service_id']), fn ($q) => $q->whereIn('service_name', array_map('strtolower', $names)))
        ) as $name => $times) {
            if (isset($ids[strtolower((string) $name)])) {
                $failures[strtolower((string) $name)] = $times;
            }
        }

        $told = [];
        foreach ($failures as $name => $times) {
            $many = array_filter(self::windows($times, $ticks, $minutes * 60), fn (array $w) => $w['calls'] >= $count);
            if (!$many) {
                continue;
            }
            $answered = $this->times($begin, 'service_name', fn ($q) => $q
                ->where('service_name', $name)->where('outcome', 'ok'))[$name] ?? [];
            $answered = self::windows($answered, array_keys($many), $minutes * 60);
            $many = array_filter($many, fn (int $tick) => $answered[$tick]['calls'] === 0, ARRAY_FILTER_USE_KEY);
            if (!$many || $this->isLeftOut($ids[$name], $names[$ids[$name]], $settings, $states, max(array_keys($many)), $begin)) {
                continue;
            }
            foreach ($many as $tick => $window) {
                if (self::isNews($states, "api:{$ids[$name]}", $tick)) {
                    $told[$ids[$name]] = $window;
                }
            }
        }

        $silent = [];
        foreach (Health::isOn() ? Health::failing($this->now) : [] as $id => $api) {
            if (isset($names[$id]) && !$this->isLeftOut($id, $names[$id], $settings, $states, $api['seen'], $begin)
                && self::isNews($states, "api:$id", $api['seen'])) {
                $silent[$id] = $api;
            }
        }

        $last = $this->lastCalls($told);
        $findings = [];
        foreach ($told as $id => $of) {
            $name = self::name($names[$id]);
            $label = strcasecmp($labels[$id], $name) === 0 ? '' : $labels[$id];
            $shown = $label === '' ? $name : "$label ($name)";
            $findings[] = self::finding("api:$id", $id, $name, "$shown: " . self::count($of['calls'], 'call') . ' failed within '
                . self::count($minutes, 'minute') . ' and none was answered, the last '
                . $this->describe($last[$id]) . " with status {$last[$id]->status_code}." . $this->failingSince($names[$id], $this->now - $minutes * 60)
                . $this->reach($id, true), $last[$id]) + ['label' => $label];
        }
        foreach ($silent as $id => $api) {
            $name = self::name($names[$id]);
            $label = strcasecmp($labels[$id], $name) === 0 ? '' : $labels[$id];
            $shown = $label === '' ? $name : "$label ($name)";
            $findings[] = self::finding("api:$id", $id, $name, "$shown does not answer DreamFactory: {$api['why']}. Asked every "
                . self::count(intdiv(Health::EVERY_SECONDS, 60), 'minute') . ', no answer since ' . $this->clock->at($api['since']) . '.'
                . $this->failingSince($names[$id], $api['since']) . $this->reach($id, false)) + ['label' => $label];
        }

        return self::found(
            $findings,
            'API failing',
            fn (string $name) => "The API \"$name\" is failing",
            fn (int $n) => "$n APIs are failing",
            'service'
        );
    }

    /**
     * " Its calls have failed since 2026-12-25 21:34 UTC.": the first call that failed after the last one that was
     * answered. Empty when there is none, or none before $known, which the message has already.
     */
    private function failingSince(string $name, ?int $known = null): string
    {
        $log = fn () => DB::table(Conditions::REQUEST_LOG)->where('service_name', strtolower($name));
        $answered = (int) $log()->where('outcome', 'ok')->max('id');
        $first = $log()->where('id', '>', $answered)->where('outcome', 'failed')->where('status_code', '>=', 500)
            ->orderBy('id')->value('occurred_at');
        $at = $first === null ? null : Carbon::parse($first)->getTimestamp();

        return $at === null || ($known !== null && $at >= $known) ? '' : ' Its calls have failed since ' . $this->clock->at($at) . '.';
    }

    /** Who can call an API: keys, and people with a role of their own. Empty when that cannot be read. */
    private function reach(int $id, bool $called): string
    {
        $who = $this->who($id);
        if ($who === null) {
            return '';
        }
        ['keys' => $keys, 'people' => $people] = $who;
        $names = array_map(fn ($name) => '"' . self::name((string) $name) . '"', $who['names']);
        $says = match (true) {
            $keys === 0 && $people === 0 && !$called => 'No key can call it, nobody is affected.',
            $keys === 0                  => 'No key can call it.',
            $keys === 1                  => "Affected: the key $names[0].",
            default                      => "Affected: $keys keys that can call it, " . implode(', ', $names)
                . ($keys > count($names) ? ' and ' . ($keys - count($names)) . ' more' : '') . '.',
        };

        return " $says" . ($people > 0 ? ' ' . self::count($people, 'user') . ' can call it signed in.' : '');
    }

    private function who(int $id): ?array
    {
        return array_key_exists($id, $this->who) ? $this->who[$id] : $this->who[$id] = Failing::whoCanCall($id);
    }

    /**
     * Whether a failing API is left out: no key and no person can call it and nobody but the admin interface did, or it
     * failed when the rule was turned on and has not answered since. A rule about this one API leaves out only the latter.
     */
    private function isLeftOut(int $id, string $name, array $settings, array &$states, int $seen, ?int $calledSince): bool
    {
        $state = $states["api:$id"] ?? null;
        if (($state['what'] ?? null) === Failing::KNOWN) {
            $states["api:$id"]['seen'] = max($state['seen'], $seen);

            return true;
        }
        $who = isset($settings['service_id']) ? null : $this->who($id);
        if ($who === null || $who['keys'] + $who['people'] > 0) {
            return false;
        }

        return $calledSince === null || !DB::table(Conditions::REQUEST_LOG)->where('service_name', strtolower($name))->where('outcome', 'failed')
            ->where('occurred_at', '>=', self::local($calledSince))->where(fn ($q) => $q->whereNull('console')->orWhere('console', false))
            ->tap(self::withoutPages(...))->exists();
    }

    /** Leaves out what the pages of the admin interface read with its own key; a program that sent that key counts. */
    private static function withoutPages($query): void
    {
        $own = DB::table('app')->where('name', 'admin')->value('id');
        if ($own === null) {
            return;
        }
        $query->where(function ($q) use ($own): void {
            $q->whereNull('app_id')->orWhere('app_id', '<>', $own);
            if (Schema::hasColumn(Conditions::REQUEST_LOG, 'not_interface')) {
                $q->orWhereNotNull('not_interface');
            }
        });
    }

    // ---- server.problem ----------------------------------------------------

    private function server(int $from, array &$states): array
    {
        $findings = [];
        $id = 0;
        foreach (ServerHealth::problems($this->now, $from) as $check => $problem) {
            $id++;
            // A time that is over is news of its own, next to a problem there is now.
            if (self::isNews($states, "server:$check" . ($problem['gone'] ? ':gone' : ''), $problem['at'])) {
                $findings[] = self::finding("server:$check" . ($problem['gone'] ? ':gone' : ''), $id, $problem['name'], $problem['line'])
                    + ['gone' => $problem['gone'], 'check' => $check];
            }
        }

        return self::found(
            $findings,
            'Server problem',
            fn (string $name, array $some) => $some[0]['gone'] ? "The server had a problem: $name" : "The server has a problem: $name",
            fn (int $n) => "The server has $n problems",
            'check'
        );
    }

    // ---- key.changed -------------------------------------------------------

    private function changed(array $settings, int $from, array &$states): array
    {
        $rows = DB::table(Conditions::CHANGE_LOG)
            ->where('record_type', 'key')
            ->where('at', '>=', State::text($from))
            ->whereIn('action', ['changed', 'deleted'])
            ->when($settings['app_id'] ?? null, fn ($q, $id) => $q->where('record_id', (string) $id))
            ->orderBy('id')->limit(self::MAX_CHANGES)
            ->get(['id', 'at', 'actor', 'via', 'record_id', 'record_name', 'action', 'changes']);

        $findings = [];
        foreach ($rows as $row) {
            $does = self::changeOf($row);
            $subject = "app:{$row->record_id}";
            $state = $states[$subject] ?? null;
            if ($does === null || ($state && $row->id <= $state['last_id'])) {
                continue;
            }
            $at = Carbon::parse($row->at, 'UTC')->getTimestamp();
            // A key that is stopped and started again is news each time; the same once more is not.
            $isNews = $state === null || $state['what'] !== $does || $at - $state['seen'] >= self::QUIET_SECONDS;
            $states[$subject] = [
                'what'    => $does,
                'last_id' => (int) $row->id,
                'fired'   => $isNews ? $at : $state['fired'],
                'seen'    => $at,
            ];
            if (!$isNews) {
                continue;
            }
            $id = (int) $row->record_id;
            $name = self::name((string) ($row->record_name ?? "key {$row->record_id}"));
            $who = self::name((string) ($row->actor ?? $row->via ?? ''));
            $findings[] = self::finding($subject, $id, $name, "\"$name\" was $does" . ($who === '' ? '' : " by $who")
                . ' at ' . $this->clock->at($at) . '.' . $this->oldKeyOf($row, $at))
                // Each change is news of its own, whatever the key did within the hour.
                + ['subject' => "change:{$row->id}", 'fired' => $at, 'seen' => $at, 'who' => $who, 'did' => $does];
        }

        return self::found(
            $findings,
            'Key changed',
            fn (string $name, array $some) => "The key \"$name\" was " . (count($some) === 1 ? $some[0]['did'] : 'changed'),
            fn (int $n) => "$n keys were changed"
        );
    }

    /** "stopped", "replaced and started", or null for a change that does not matter here. */
    private static function changeOf(object $row): ?string
    {
        if ($row->action === 'deleted') {
            return 'deleted';
        }
        $did = [];
        foreach ((array) json_decode((string) $row->changes, true) as $line) {
            $field = is_array($line) ? $line['field'] ?? null : null;
            if ($field === 'api_key') {
                $did[0] = 'replaced';
            } elseif ($field === 'is_active' && array_key_exists('new', $line)) {
                $did[1] = $line['new'] ? 'started' : 'stopped';
            }
        }
        ksort($did);

        return $did ? implode(' and ', $did) : null;
    }

    /** Until when the replaced key goes on working, where it was given time for that. */
    private function oldKeyOf(object $row, int $at): string
    {
        $isNew = false;
        $until = null;
        foreach ((array) json_decode((string) $row->changes, true) as $line) {
            $field = is_array($line) ? $line['field'] ?? null : null;
            $isNew = $isNew || $field === 'api_key';
            $until = $field === 'old_key_until' && is_string($line['new'] ?? null) ? $line['new'] : $until;
        }
        $until = $isNew && $until ? strtotime("$until UTC") : false;
        if (!$isNew) {
            return '';
        }

        return $until && $until > $at ? ' The old key works until ' . $this->clock->at($until) . '.' : ' The old key does not work any more.';
    }

    // ---- reading the request log -------------------------------------------

    /**
     * Refused calls of known keys by app and second. What was tried in the admin interface is not among them: the
     * alerts are about those who use a key, and the request log lists the tests.
     */
    private function refusals(int $from, array $reasons, ?int $appId): array
    {
        return $this->times($from, 'app_id', fn ($q) => $q->where('outcome', 'refused')
            ->whereIn('reason', $reasons)
            ->where(fn ($q) => $q->whereNull('console')->orWhere('console', false))
            ->when($appId, fn ($q, $id) => $q->where('app_id', $id), fn ($q) => $q->whereNotNull('app_id')));
    }

    /**
     * Calls counted by second, which keeps the answer small however many there are.
     *
     * @return array<int|string, array<int, array{calls: int, last_id: int}>>
     */
    private function times(int $from, string $by, \Closure $which): array
    {
        $floor = $this->floors[$from] ??= $this->floor($from);
        if ($floor === 0) {
            return [];
        }
        $rows = DB::table(Conditions::REQUEST_LOG)
            // The id narrows the search in every index; the time decides.
            ->where('id', '>=', $floor)
            ->where('occurred_at', '>=', self::local($from))
            ->tap($which)
            ->groupBy($by, 'occurred_at')->orderBy('occurred_at')
            ->selectRaw("$by, occurred_at, count(*) as calls, max(id) as last_id")
            ->get();
        $found = [];
        foreach ($rows as $row) {
            $time = Carbon::parse($row->occurred_at)->getTimestamp();
            $key = $by === 'service_name' ? strtolower($row->$by) : (int) $row->$by;
            $found[$key][$time] = [
                'calls'   => (int) $row->calls + ($found[$key][$time]['calls'] ?? 0),
                'last_id' => max((int) $row->last_id, $found[$key][$time]['last_id'] ?? 0),
            ];
        }

        return $found;
    }

    /**
     * The id the log had a minute before that time, 0 when there is nothing since. The lowest of several, because
     * calls that end at the same moment may be stored in any order.
     */
    private function floor(int $from): int
    {
        return (int) DB::table(Conditions::REQUEST_LOG)
            ->where('occurred_at', '>=', self::local($from - 60))
            ->orderBy('occurred_at')->orderBy('id')->limit(200)->pluck('id')->min();
    }

    /** The log keeps the time of the application (app.timezone). */
    private static function local(int $time): string
    {
        return Carbon::createFromTimestamp($time, date_default_timezone_get())->format('Y-m-d H:i:s');
    }

    /** @return array<int, object> the last call of each finding, by the same key */
    private function lastCalls(array $told): array
    {
        $rows = collect();
        foreach (array_chunk(array_column($told, 'last_id'), 500) as $ids) {
            $rows = $rows->concat(DB::table(Conditions::REQUEST_LOG)->whereIn('id', $ids)->get(array_merge([
                'id', 'service_name', 'table_name', 'verb', 'status_code', 'occurred_at', 'reason', 'caller', 'console',
            ], $this->hasAddresses() ? ['client_ip'] : [])));
        }
        $rows = $rows->keyBy('id');

        return array_map(fn (array $of) => $rows[$of['last_id']], $told);
    }

    private function hasAddresses(): bool
    {
        return $this->addresses ??= Schema::hasColumn(Conditions::REQUEST_LOG, 'client_ip');
    }

    /**
     * The name a key has now, or had last; an agent's key goes by the name of the agent. When a deleted key made
     * the call and another one has its number now, it is the name the log has.
     */
    private function keyNames(array $ids, array $last): array
    {
        $names = [];
        foreach (array_chunk($ids, 500) as $some) {
            $names += DB::table('app')->whereIn('id', $some)->pluck('name', 'id')->all();
        }
        $this->givenAgain = $this->ofDeletedKeys(array_keys($names), $last);
        $names = array_diff_key($names, $this->givenAgain);
        $shown = [];
        foreach ($ids as $id) {
            $name = (string) ($names[$id] ?? '');
            $caller = (string) ($last[$id]->caller ?? '');
            $shown[$id] = self::name($name === '' || str_starts_with($name, 'agent:') ? ($caller ?: $name) : $name)
                ?: "key $id";
        }

        return $shown;
    }

    /**
     * Which of these keys only have the number of the one that made the last call: some databases give the number of
     * a deleted key to the next new one. The call is older than the key, or came with an old key, and only the one
     * before was ever replaced or deleted.
     *
     * @param int[] $ids keys there are
     * @return array<int, true> by id
     */
    private function ofDeletedKeys(array $ids, array $last): array
    {
        if (!$ids || !Schema::hasColumn('app', 'created_date')) {
            return [];
        }
        $retired = Schema::hasColumn(Conditions::OLD_KEYS, 'retired_at') ? fn (array $some) => DB::table(Conditions::OLD_KEYS)
            ->whereIn('app_id', $some)->groupBy('app_id')->selectRaw('app_id, max(retired_at) as retired_at')->pluck('retired_at', 'app_id')->all() : fn () => [];
        $found = [];
        foreach (array_chunk($ids, 500) as $some) {
            $old = $retired($some);
            foreach (DB::table('app')->whereIn('id', $some)->whereNotNull('created_date')->pluck('created_date', 'id') as $id => $made) {
                $made = strtotime($made);
                if (strtotime($last[$id]->occurred_at) < $made
                    || ($last[$id]->reason === self::OLD && isset($old[$id]) && strtotime($old[$id]) < $made)
                ) {
                    $found[$id] = true;
                }
            }
        }

        return $found;
    }

    // ---- time --------------------------------------------------------------

    /** The minutes to evaluate, oldest first; the last one is now. */
    private function ticks(int $from): array
    {
        $ticks = [];
        for ($tick = $this->now; $tick > $from || !$ticks; $tick -= 60) {
            $ticks[] = $tick;
        }

        return array_reverse($ticks);
    }

    /** Calls in the $length seconds up to each tick. */
    private static function windows(array $times, array $ticks, int $length): array
    {
        $at = array_keys($times);
        $windows = [];
        [$first, $next, $calls, $lastId] = [0, 0, 0, 0];
        foreach ($ticks as $tick) {
            while (isset($at[$next]) && $at[$next] <= $tick) {
                $calls += $times[$at[$next]]['calls'];
                $lastId = max($lastId, $times[$at[$next]]['last_id']);
                $next++;
            }
            while ($first < $next && $at[$first] <= $tick - $length) {
                $calls -= $times[$at[$first]]['calls'];
                $first++;
            }
            $windows[$tick] = ['calls' => $calls, 'last_id' => $lastId];
        }

        return $windows;
    }

    /** Notes that something was seen, and says whether to tell. */
    private static function isNews(array &$states, string $subject, int $time): bool
    {
        $state = $states[$subject] ?? null;
        if ($state && $time <= $state['seen']) {
            return false;
        }
        $isNews = !$state || $state['what'] === Failing::ANSWERED || $time - $state['seen'] >= self::QUIET_SECONDS;
        $states[$subject] = [
            'what'    => null,
            'last_id' => 0,
            'fired'   => $isNews ? $time : $state['fired'],
            'seen'    => $time,
        ];

        return $isNews;
    }

    // ---- words -------------------------------------------------------------

    /** One key or API a rule has something to tell about. */
    private static function finding(string $about, int $id, string $name, string $line, ?object $call = null): array
    {
        return ['about' => $about, 'id' => $id, 'name' => $name, 'line' => $line,
            'address' => $call ? self::addressOf($call) : ''];
    }

    /**
     * @param \Closure $one  the title about one of them: fn (string $name, array $findings): string
     * @param \Closure $many the title about several: fn (int $count): string
     */
    private static function found(
        array $findings,
        string $what,
        \Closure $one,
        \Closure $many,
        string $field = 'key_name'
    ): array {
        return ['findings' => $findings, 'what' => $what, 'one' => $one, 'many' => $many, 'field' => $field];
    }

    /** Empty when the log has none. */
    private static function addressOf(object $call): string
    {
        return (string) filter_var($call->client_ip ?? '', FILTER_VALIDATE_IP);
    }

    /** "GET claims/members at 2026-12-25 19:59 UTC from the address 203.0.113.7", without anything a caller could have typed freely. */
    private function describe(object $call): string
    {
        $service = (string) $call->service_name;
        $this->services ??= array_change_key_case(DB::table('service')->pluck('id', 'name')->all());
        $path = preg_match('/^[\w.-]{1,64}$/', $service)
            && isset($this->services[strtolower($service)]) ? $service : 'an unknown API';
        $table = (string) $call->table_name;
        if ($path === $service && preg_match('/^[\p{L}_][\p{L}\p{N}_.$-]{0,63}$/u', $table) && !preg_match('/\d{4}/', $table)) {
            $path .= "/$table";
        }

        $address = self::addressOf($call);

        return "{$call->verb} $path at " . $this->clock->at(Carbon::parse($call->occurred_at)->getTimestamp())
            . ($call->console ? ' from the admin interface' : '')
            . ($address === '' ? '' : ($call->console ? ', address ' : ' from the address ') . $address);
    }

    private static function count(int $n, string $what): string
    {
        return "$n $what" . ($n === 1 ? '' : 's');
    }

    private static function name(string $name): string
    {
        $name = trim(preg_replace('/[\s\p{C}]+/u', ' ', mb_scrub($name)) ?? '');

        return mb_strlen($name) > 80 ? mb_substr($name, 0, 79) . '…' : $name;
    }
}
