<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\Alerts\Models\AlertRule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use ServiceManager;

/**
 * Asks the APIs themselves whether they answer, for the rules that tell when an
 * API is failing: an API that nobody calls at the moment has no failed calls in
 * the request log.
 *
 * It asks what the start page of the admin interface asks: a database for the
 * names of its tables, a file storage for its first folder, a remote service
 * for its first page. Only APIs with a call in the request log within a week are
 * asked, one after the other, each at most every five minutes, and only while a
 * rule wants to know. Scripts and other APIs are not asked, because a call could
 * do more than read.
 *
 * An API that does not answer in time ends the process that asked. The next one
 * finds the mark it left, notes that there was no answer and goes on.
 */
final class Health
{
    public const EVERY_SECONDS = 300;

    /** One answer that did not come is no news yet. */
    private const TIMES = 2;
    private const LIMIT_SECONDS = 20;
    /** A result that is older says nothing about now. */
    private const STANDS_SECONDS = 900;
    private const KNOWN_SECONDS = 7 * 86400;

    private const NO_ANSWER = 'time';

    /** What is asked, by the group of the type: resource and parameters. */
    private const QUESTIONS = [
        'Database'       => ['_table', ['as_list' => true, 'refresh' => true]],
        'Big Data'       => ['_table', ['as_list' => true, 'refresh' => true]],
        'File'           => ['', []],
        'Excel'          => ['', []],
        'Remote Service' => ['', []],
    ];
    private const REMOTE = 'Remote Service';

    /** What went wrong: a word to keep, how it shows in the message of the error, and how it is told. */
    private const REASONS = [
        self::NO_ANSWER => ['/timed?[ -]?out|timeout/i', 'there was no answer in time'],
        'host'  => ['/resolve host|getaddrinfo|translate host name|name or service not known|unknown host/i', 'its host was not found'],
        'tls'   => ['/\b(ssl|tls)\b|certificate/i', 'no secure connection could be made'],
        'login' => ['/access denied|(authentication|login|logon) failed|invalid (password|credentials)|not authorized|unauthorized/i', 'the login was not accepted'],
        'name'  => ['/unknown database|database .{1,80} does not exist|cannot open database/i', 'the database was not found'],
        'reach' => ['/refused|connect|unreachable|no route|gone away/i', 'it could not be reached'],
        'error' => ['//', 'it answered with an error'],
    ];

    /** Replaces the call in tests: fn (object $api, string $resource, array $parameters): ?string */
    public static ?\Closure $ask = null;

    /** @return int how many were asked */
    public static function run(): int
    {
        $asked = 0;
        try {
            if (!self::isWanted()) {
                return 0;
            }
            $now = Carbon::now()->getTimestamp();
            self::noteUnanswered($now);
            $due = self::due($now);
            if (!$due || !State::claimAsking($now, self::LIMIT_SECONDS + 10)) {
                return 0;
            }
            foreach ($due as $api) {
                $start = Carbon::now()->getTimestamp();
                State::claimAsking($start, self::LIMIT_SECONDS + 10, true);
                State::saveApi($api->id, ['busy_until' => State::text($start + self::LIMIT_SECONDS)]);
                self::note($api->id, $start, self::ask($api));
                $asked++;
            }
            State::endAsking();
        } catch (\Throwable $e) {
            Log::warning('[df-alerts] APIs not asked: ' . get_class($e));
        }

        return $asked;
    }

    /**
     * The APIs that did not answer several times in a row.
     *
     * @return array<int, array{why: string, since: int, seen: int}> by id
     */
    public static function failing(int $now): array
    {
        $found = [];
        foreach (State::apis() as $id => $api) {
            if ($api['why'] !== null && $api['times'] >= self::TIMES && $now - $api['seen'] <= self::STANDS_SECONDS) {
                $found[$id] = [
                    'why'   => self::REASONS[$api['why']][1] ?? self::REASONS['error'][1],
                    'since' => $api['since'],
                    'seen'  => $api['seen'],
                ];
            }
        }

        return $found;
    }

    /** Whether rules on failing APIs also learn of APIs that nobody calls. */
    public static function isOn(): bool
    {
        return (bool) config('alerts.check_apis', true);
    }

    /** Whether this API, or any when none is given, is one that can be asked. */
    public static function canAsk(?int $id = null): bool
    {
        return self::isOn() && ($id === null
            || isset(self::QUESTIONS[self::groupOf((string) DB::table('service')->where('id', $id)->value('type'))]));
    }

    private static function isWanted(): bool
    {
        return config('alerts.enabled', true) && self::isOn()
            && in_array(Conditions::FAILING, Conditions::available(), true) && self::rules()->exists();
    }

    /** Rules whose channel is there and on. */
    private static function rules()
    {
        return AlertRule::where('is_active', true)->where('event_pattern', Conditions::FAILING)
            ->whereIn('channel_id', DB::table('alert_channels')->where('is_active', true)->select('id'));
    }

    /** The process that asked them has ended without an answer. */
    private static function noteUnanswered(int $now): void
    {
        foreach (State::apis() as $id => $api) {
            if ($api['until'] !== null && $api['until'] < $now) {
                self::note($id, $api['until'] - self::LIMIT_SECONDS, self::NO_ANSWER);
            }
        }
    }

    /** @return object[] the ones that were not asked for the longest time first */
    private static function due(int $now): array
    {
        $only = self::rules()->get()->map(fn (AlertRule $rule) => $rule->conditions['service_id'] ?? null);
        $known = State::apis();
        $floor = null;
        $due = [];
        $apis = DB::table('service')->where('is_active', true)
            ->when(!$only->contains(null), fn ($q) => $q->whereIn('id', $only->all()))
            ->get(['id', 'name', 'type']);
        foreach ($apis as $api) {
            $api->id = (int) $api->id;
            $seen = $known[$api->id]['seen'] ?? 0;
            $api->group = $now - $seen < self::EVERY_SECONDS ? '' : self::groupOf((string) $api->type);
            if (isset(self::QUESTIONS[$api->group])) {
                $floor ??= self::floor($now - self::KNOWN_SECONDS);
                if ($floor > 0 && self::isKnown((string) $api->name, $floor)) {
                    $due[] = [$seen, $api];
                }
            }
        }
        usort($due, fn ($a, $b) => $a[0] <=> $b[0]);

        return array_column($due, 1);
    }

    private static function groupOf(string $type): string
    {
        try {
            return (string) ServiceManager::getServiceType($type)?->getGroup();
        } catch (\Throwable $e) {
            // The type is not installed any more.
            return '';
        }
    }

    /** Somebody called it, or looked at it in the admin interface. */
    private static function isKnown(string $name, int $floor): bool
    {
        return DB::table(Conditions::REQUEST_LOG)->where('service_name', strtolower($name))
            ->where('id', '>=', $floor)->exists();
    }

    /** The first id of the log since then, 0 when there is none. */
    private static function floor(int $since): int
    {
        return (int) DB::table(Conditions::REQUEST_LOG)
            ->where('occurred_at', '>=', Carbon::createFromTimestamp($since, date_default_timezone_get())->format('Y-m-d H:i:s'))
            ->orderBy('occurred_at')->orderBy('id')->limit(200)->pluck('id')->min();
    }

    /** @return string|null what went wrong, one of REASONS */
    private static function ask(object $api): ?string
    {
        [$resource, $parameters] = self::QUESTIONS[$api->group];
        if (self::$ask) {
            return self::reasonOf((self::$ask)($api, $resource, $parameters));
        }
        self::endAfter(self::LIMIT_SECONDS);
        try {
            $response = ServiceManager::handleRequest($api->name, 'GET', $resource, $parameters, [], null, null, false);
            $status = $response->getStatusCode();
            // The first page of a remote service may not exist; saying so is an answer.
            if ($status < 400 || ($api->group === self::REMOTE && $status < 500)) {
                return null;
            }
            $content = $response->getContent();
            $message = is_array($content) ? $content['error']['message'] ?? '' : '';

            return self::reasonOf(is_string($message) ? $message : '');
        } catch (\Throwable $e) {
            return self::reasonOf($e->getMessage());
        } finally {
            self::endAfter(0);
        }
    }

    /** Drivers wait as long as they like, so the limit has to come from outside. 0 = no limit. */
    private static function endAfter(int $seconds): void
    {
        if (function_exists('pcntl_alarm') && function_exists('pcntl_signal')) {
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_alarm($seconds);
        }
    }

    /** Messages can hold names of hosts and accounts, so only their kind is kept. */
    private static function reasonOf(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }
        foreach (self::REASONS as $name => [$pattern]) {
            if (preg_match($pattern, $message)) {
                return $name;
            }
        }

        return 'error';
    }

    private static function note(int $id, int $at, ?string $why): void
    {
        $before = State::apis()[$id] ?? null;
        $goesOn = $why !== null && $before && $before['why'] !== null
            && $at - $before['seen'] <= self::STANDS_SECONDS;
        State::saveApi($id, [
            'what'       => $why,
            'last_id'    => $why === null ? 0 : ($goesOn ? $before['times'] + 1 : 1),
            'fired_at'   => State::text($goesOn ? $before['since'] : $at),
            'seen_at'    => State::text($at),
            'busy_until' => null,
        ]);
    }
}
