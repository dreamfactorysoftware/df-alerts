<?php

namespace DreamFactory\Core\Alerts\Http\Controllers;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertLog;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\Changes;
use DreamFactory\Core\Alerts\Support\ChannelState;
use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use DreamFactory\Core\Alerts\Support\Clock;
use DreamFactory\Core\Alerts\Support\Conditions;
use DreamFactory\Core\Alerts\Support\Defaults;
use DreamFactory\Core\Alerts\Support\Delivery;
use DreamFactory\Core\Alerts\Support\Failing;
use DreamFactory\Core\Alerts\Support\Mail;
use DreamFactory\Core\Alerts\Support\Place;
use DreamFactory\Core\Alerts\Support\State;
use DreamFactory\Core\Alerts\Support\TestMessage;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ConflictResourceException;
use DreamFactory\Core\Utility\ResponseFactory;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * Read + manage endpoints backing the Alerts admin UI.
 */
class AlertsController extends Controller
{
    public function log()
    {
        return response()->json(['resource' => AlertLog::orderBy('id', 'desc')->limit(100)->get()->map(fn (AlertLog $entry) => $entry->toArray() + [
            // a message somebody sent to try the channel
            'is_test' => $entry->event_name === AlertLog::TEST,
            // why nothing was sent: nobody, channel_off, or null for everything else and where it is not known
            'skipped' => $entry->status === 'skipped' ? (json_decode((string) $entry->payload_sent, true)['skipped'] ?? null) : null,
        ])]);
    }

    public function channels()
    {
        Defaults::ensure();
        $channels = AlertChannel::orderBy('id')->get();
        $states = ChannelState::of($channels);
        $rows = $channels->map(fn($c) => [
            'id'        => $c->id,
            'name'      => $c->name,
            'type'      => $c->type,
            'is_active' => (bool) $c->is_active,
            'target'    => self::target($c),
            // how the last delivery went, and when it was last tested (UTC)
            'last_test_at' => $c->last_test_at ? substr((string) $c->last_test_at, 0, 19) : null,
            'last_ok'      => $c->last_ok,
            'last_error'   => $c->last_error,
            // zone of the times in its messages; null: the one of the server
            'timezone'     => ((array) $c->config)['timezone'] ?? null,
        ] + $states[$c->id] + self::settingsOf($c));
        return response()->json(['resource' => $rows, 'mail' => Mail::status(), 'server' => [
            // what messages say about this server; links are left out while the address is not known
            'address'  => Place::origin(),
            'name'     => Place::name(),
            'timezone' => Place::timezone(),
        ]]);
    }

    public function rules()
    {
        Defaults::ensure();
        $channels = AlertChannel::pluck('name', 'id');
        $rows = AlertRule::orderBy('id')->get()->map(fn($r) => [
            'id'                 => $r->id,
            'name'               => $r->name,
            'event_pattern'      => $r->event_pattern,
            'channel'            => $channels[$r->channel_id ?? 0] ?? '—',
            'channel_id'         => $r->channel_id,
            'severity'           => $r->severity,
            'rate_limit_seconds' => (int) ($r->rate_limit_seconds ?? 0),
            'template_message'   => is_array($r->template) ? ($r->template['message'] ?? '') : '',
            'is_active'          => (bool) $r->is_active,
            'conditions'         => self::conditionsOf($r),
        ]);
        // the time up to which conditions were evaluated (UTC)
        return response()->json(['resource' => $rows, 'checked_at' => State::checkedAt(), 'failing_now' => Failing::forRules()]);
    }

    public function storeRule(Request $request)
    {
        $d = $request->json()->all();
        $event = $d['event_pattern'] ?? 'system.*';
        if (!is_string($event)) {
            return ResponseFactory::sendException(new BadRequestException('The event_pattern of a rule must be text.'));
        }
        try {
            $conditions = Conditions::has($event) ? Conditions::checked($event, $d['conditions'] ?? null) : null;
        } catch (BadRequestException $e) {
            return ResponseFactory::sendException($e);
        }
        $rule = AlertRule::create([
            'name'               => $d['name'] ?? 'New rule',
            'event_pattern'      => $event,
            'conditions'         => $conditions,
            'channel_id'         => $d['channel_id'] ?? optional(AlertChannel::query()->orderBy('id')->first())->id,
            'severity'           => $d['severity'] ?? 'info',
            'rate_limit_seconds' => (int) ($d['rate_limit_seconds'] ?? 0),
            'template'           => !empty($d['template_message']) ? ['message' => $d['template_message']] : null,
            'is_active'          => true,
        ]);
        Changes::created($rule);
        return response()->json(['id' => $rule->id] + self::failingNow([$rule]));
    }

    public function updateRule(Request $request, $id)
    {
        $rule = AlertRule::find($id);
        if (!$rule) {
            return response()->json(['error' => 'not found'], 404);
        }
        $before = Changes::of($rule);
        $d = $request->json()->all();
        if (isset($d['event_pattern']) && !is_string($d['event_pattern'])) {
            return ResponseFactory::sendException(new BadRequestException('The event_pattern of a rule must be text.'));
        }
        $rule->fill(array_intersect_key($d, array_flip([
            'name', 'event_pattern', 'channel_id', 'severity', 'rate_limit_seconds', 'is_active',
        ])));
        if (array_key_exists('template_message', $d)) {
            $rule->template = $d['template_message'] !== '' ? ['message' => $d['template_message']] : null;
        }
        $event = (string) $rule->event_pattern;
        if (!Conditions::has($event)) {
            if ($rule->isDirty('event_pattern')) {
                $rule->conditions = null;
            }
        } elseif (array_key_exists('conditions', $d) || $rule->isDirty('event_pattern')) {
            try {
                $rule->conditions = Conditions::checked($event, $d['conditions'] ?? null);
            } catch (BadRequestException $e) {
                return ResponseFactory::sendException($e);
            }
        }
        if ($rule->isDirty('event_pattern')) {
            State::forget((int) $rule->id);
        }
        $moved = $rule->isDirty('channel_id');
        $startsNow = $rule->is_active && ($rule->isDirty('is_active') || $rule->isDirty('event_pattern'));
        $rule->save();
        Changes::changed($rule, $before);
        if ($moved) {
            State::retryNow([(int) $rule->id]);
        }
        return response()->json(['id' => $rule->id] + ($startsNow ? self::failingNow([$rule]) : []));
    }

    public function deleteRule($id)
    {
        $rule = AlertRule::find($id);
        $before = Changes::of($rule);
        AlertRule::where('id', $id)->delete();
        State::forget((int) $id);
        if ($rule) {
            Changes::deleted($rule, $before);
        }
        return response()->json(['success' => true]);
    }

    /** Sends a test message that says what the channel will tell. */
    public function testChannel(Request $request, $id)
    {
        $ch = AlertChannel::find($id);
        if (!$ch) {
            return response()->json(['error' => 'not found'], 404);
        }
        $message = TestMessage::for($ch);
        $result = Delivery::test($ch, $message);
        AlertLog::create([
            'channel_id'    => $ch->id,
            'event_name'    => AlertLog::TEST,
            'payload_sent'  => json_encode(['text' => $message->text]),
            'status'        => $result->arrived ? 'sent' : 'failed',
            'response_code' => $result->code,
            'error_message' => $result->error,
        ]);
        if ($result->arrived) {
            State::retryNow(AlertRule::where('channel_id', $ch->id)->pluck('id')->all());
        }

        return response()->json(['status' => $result->ok ? 'sent' : 'failed']
            + ($result->code === null ? [] : ['code' => $result->code])
            + ($result->ok ? [] : ['message' => $result->error])
            + ['channel' => ChannelState::of(collect([$ch]))[$ch->id]]);
    }

    /** The ready rules, for a channel (?channel_id=) which of them it has, and which APIs are failing at this moment. */
    public function presets(Request $request)
    {
        $channelId = (int) $request->query('channel_id');

        return response()->json(['resource' => array_map(fn (array $p) => $p + [
            'rule_id' => $channelId ? self::presetRule($channelId, $p['event_pattern'])?->id : null,
        ], Conditions::presets()), 'failing_now' => Failing::now()]);
    }

    /** Adds the ready rules a channel does not have yet; {"events": [...]} picks some of them. */
    public function storePresets(Request $request)
    {
        $d = $request->json()->all();
        $channel = is_numeric($d['channel_id'] ?? null) ? AlertChannel::find((int) $d['channel_id']) : null;
        if (!$channel) {
            return ResponseFactory::sendException(new BadRequestException('Name the channel in channel_id.'));
        }
        $presets = array_column(Conditions::presets(), null, 'event_pattern');
        $wanted = $d['events'] ?? array_keys($presets);
        $unknown = is_array($wanted) ? array_filter($wanted, fn ($w) => !is_string($w) || !isset($presets[$w])) : [1];
        if ($unknown) {
            return ResponseFactory::sendException(new BadRequestException(
                'The events must be some of: ' . implode(', ', array_keys($presets)) . '.'
            ));
        }

        $made = [];
        $rows = DB::transaction(function () use ($wanted, $presets, $channel, &$made) {
            $made = [];
            // Two requests at the same time: the second one waits and finds the rules of the first.
            AlertChannel::whereKey($channel->id)->lockForUpdate()->first();
            $rows = [];
            foreach (array_unique($wanted) as $event) {
                $rule = self::presetRule((int) $channel->id, $event);
                $created = $rule === null;
                $rule ??= AlertRule::create([
                    'name'               => $presets[$event]['name'],
                    'event_pattern'      => $event,
                    'conditions'         => (array) $presets[$event]['conditions'],
                    'channel_id'         => $channel->id,
                    'severity'           => $presets[$event]['severity'],
                    'rate_limit_seconds' => 0,
                    'is_active'          => true,
                ]);
                if ($created) {
                    $made[] = $rule;
                }
                $rows[] = [
                    'id'            => $rule->id,
                    'name'          => $rule->name,
                    'event_pattern' => $event,
                    'is_active'     => (bool) $rule->is_active,
                    'created'       => $created,
                ];
            }

            return $rows;
        });
        array_map([Changes::class, 'created'], $made);

        return response()->json(['resource' => $rows] + self::failingNow($made));
    }

    /**
     * What is failing already when these rules start; no message comes about it until it has answered once.
     *
     * @param iterable<AlertRule> $rules
     * @return array{failing_now?: list<array>} empty when none of them is about failing APIs
     */
    private static function failingNow(iterable $rules): array
    {
        $found = Failing::known($rules);

        return $found === null ? [] : ['failing_now' => $found];
    }

    /** The rule of a channel that watches this for all keys and APIs. */
    private static function presetRule(int $channelId, string $event): ?AlertRule
    {
        return AlertRule::where('channel_id', $channelId)->where('event_pattern', $event)->orderBy('id')->get()
            ->first(fn ($r) => !isset($r->conditions['app_id']) && !isset($r->conditions['service_id']));
    }

    /** Friendly catalog of the events df-alerts actually emits (for the UI picker). */
    public function events()
    {
        return response()->json(['resource' => array_merge([
            ['label' => 'Role — created',       'pattern' => 'system.role.created'],
            ['label' => 'Role — edited',        'pattern' => 'system.role.modified'],
            ['label' => 'Role — deleted',       'pattern' => 'system.role.deleted'],
            ['label' => 'Role — any change',    'pattern' => 'system.role.*'],
            ['label' => 'Service — created',    'pattern' => 'system.service.created'],
            ['label' => 'Service — edited',     'pattern' => 'system.service.modified'],
            ['label' => 'Service — deleted',    'pattern' => 'system.service.deleted'],
            ['label' => 'Service — any change', 'pattern' => 'system.service.*'],
            ['label' => 'User — created',       'pattern' => 'system.user.created'],
            ['label' => 'User — deleted',       'pattern' => 'system.user.deleted'],
            ['label' => 'User — any change',    'pattern' => 'system.user.*'],
        ], Conditions::events())]);
    }

    public function storeChannel(Request $request)
    {
        $d = $request->json()->all();
        $type = $d['type'] ?? 'webhook';
        try {
            $config = self::channelConfig($type, $d);
        } catch (BadRequestException $e) {
            return ResponseFactory::sendException($e);
        }
        $channel = AlertChannel::create([
            'name'      => $d['name'] ?? 'New channel',
            'type'      => $type,
            'config'    => $config,
            'is_active' => true,
        ]);
        Changes::created($channel);
        return response()->json(['id' => $channel->id]);
    }

    /** Changes what is sent; an address that is left out stays. */
    public function updateChannel(Request $request, $id)
    {
        $channel = AlertChannel::find($id);
        if (!$channel) {
            return response()->json(['error' => 'not found'], 404);
        }
        $was = Changes::of($channel);
        $d = $request->json()->all();
        $type = $d['type'] ?? $channel->type;
        $before = (array) $channel->config;
        try {
            $given = array_intersect_key($d, array_flip(self::SETTINGS));
            $config = $given || $type !== $channel->type
                // Nothing is carried over from another type: its address would not fit.
                ? self::channelConfig($type, $given + ($type === $channel->type ? $before : []))
                : $before;
        } catch (BadRequestException $e) {
            return ResponseFactory::sendException($e);
        }
        if ($type !== $channel->type || $config != $before) {
            $channel->fill(['type' => $type, 'config' => $config]);
            // Another address: how the last delivery went says nothing about it.
            $address = fn (array $c) => array_diff_key($c, ['timezone' => 1]);
            if (array_key_exists('last_ok', $channel->getAttributes())
                && ($channel->isDirty('type') || $address($config) != $address($before))
            ) {
                $channel->fill(array_intersect_key(ChannelState::NONE, $channel->getAttributes()));
            }
        }
        if (isset($d['name']) && is_string($d['name']) && trim($d['name']) !== '') {
            $channel->name = $d['name'];
        }
        if (isset($d['is_active'])) {
            $channel->is_active = (bool) $d['is_active'];
        }
        $startsNow = $channel->is_active && $channel->isDirty('is_active');
        $channel->save();
        Changes::changed($channel, $was);
        State::retryNow(AlertRule::where('channel_id', $channel->id)->pluck('id')->all());

        return response()->json(['id' => $channel->id]
            + ($startsNow ? self::failingNow(AlertRule::where('channel_id', $channel->id)->get()) : []));
    }

    /** A channel that rules send to is removed only together with them (?with_rules=true). */
    public function deleteChannel(Request $request, $id)
    {
        $rules = AlertRule::where('channel_id', $id)->pluck('id')->all();
        if ($rules && !$request->boolean('with_rules')) {
            $count = count($rules);

            return ResponseFactory::sendException(new ConflictResourceException(
                ($count === 1 ? 'One rule sends' : "$count rules send") . ' to this channel. '
                . 'Change or remove the rules first, or remove them with it (with_rules=true).'
            ));
        }
        $gone = [...AlertRule::whereIn('id', $rules)->get(), ...AlertChannel::where('id', $id)->get()];
        $was = array_map([Changes::class, 'of'], $gone);
        DB::transaction(function () use ($rules, $id) {
            AlertRule::whereIn('id', $rules)->delete();
            array_map([State::class, 'forget'], $rules);
            AlertChannel::where('id', $id)->delete();
        });
        array_map([Changes::class, 'deleted'], $gone, $was);

        return response()->json(['success' => true]);
    }

    private const SETTINGS = ['url', 'routing_key', 'recipients', 'service_id', 'from', 'timezone'];

    /**
     * What is stored for a channel of this type.
     *
     * @throws BadRequestException
     */
    private static function channelConfig(mixed $type, array $d): array
    {
        $zone = $d['timezone'] ?? null;
        if (!empty($zone) && !Clock::isZone($zone)) {
            throw new BadRequestException('The timezone must be the name of a time zone, for example Europe/Berlin.');
        }

        return self::addressConfig($type, $d) + (empty($zone) ? [] : ['timezone' => $zone]);
    }

    /** @throws BadRequestException */
    private static function addressConfig(mixed $type, array $d): array
    {
        if (!is_string($type) || $type === '') {
            throw new BadRequestException('The type of a channel must be text, for example slack.');
        }
        if ($type === 'email') {
            $config = ['recipients' => Mail::recipients($d['recipients'] ?? null)];
            if (!empty($d['service_id'])) {
                if (!is_numeric($d['service_id']) || !Mail::hasService((int) $d['service_id'])) {
                    throw new BadRequestException('There is no email service with this service_id.');
                }
                $config['service_id'] = (int) $d['service_id'];
            }
            if (!empty($d['from'])) {
                if (!Mail::isAddress($d['from'])) {
                    throw new BadRequestException('The sender must be an e-mail address.');
                }
                $config['from'] = $d['from'];
            }

            return $config;
        }

        $url = $d['url'] ?? null;
        $url = is_string($url) ? trim($url) : $url;
        if (is_string($url) && str_contains($url, '•')) {
            throw new BadRequestException('This is the shortened address of the list. Enter the full one, or leave url out to keep it.');
        }
        if ($url !== null && $url !== '' && ($refused = ChannelWebhook::rejection($url))) {
            throw new BadRequestException($refused);
        }
        $config = ['url' => $url];
        if ($type === 'pagerduty' && !empty($d['routing_key'])) {
            $key = is_string($d['routing_key']) ? trim($d['routing_key']) : '';
            if (!preg_match('/^[A-Za-z0-9]{32}$/', $key)) {
                throw new BadRequestException('The integration key of PagerDuty has 32 letters and digits.');
            }
            $config['routing_key'] = $key;
        }

        return $config;
    }

    /** Settings of a channel that may be shown. */
    private static function settingsOf(AlertChannel $c): array
    {
        $config = (array) $c->config;

        return match ($c->type) {
            'email'     => [
                'recipients' => array_values((array) ($config['recipients'] ?? [])),
                'service_id' => $config['service_id'] ?? null,
                'from'       => $config['from'] ?? null,
            ],
            'pagerduty' => ['has_routing_key' => !empty($config['routing_key'])],
            default     => [],
        };
    }

    private static function conditionsOf(AlertRule $r): ?array
    {
        return Conditions::has($r->event_pattern) ? Conditions::settings($r->event_pattern, $r->conditions) : null;
    }

    private static function target(AlertChannel $c): string
    {
        $config = (array) $c->config;
        if ($c->type === 'email') {
            return implode(', ', array_filter((array) ($config['recipients'] ?? []), 'is_string')) ?: 'not configured';
        }
        $url = $config['url'] ?? null;
        if (empty($url) && $c->type === 'pagerduty' && !empty($config['routing_key'])) {
            $url = Delivery::PAGERDUTY_URL;
        }
        if (is_string($url) && in_array($c->type, ['teams', 'pagerduty'], true)
            && preg_match('~^(https?://[^/?#]+)(/v2/enqueue$)?~i', $url, $m)
        ) {
            return $m[1] . ($m[2] ?? '/•••');
        }

        return self::mask($url);
    }

    private static function mask(mixed $url): string
    {
        if (!is_string($url) || !$url) {
            return 'not configured';
        }
        return preg_replace('#/services/.*$#', '/services/•••', $url);
    }
}
