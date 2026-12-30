<?php

namespace DreamFactory\Core\Alerts\Handlers;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertLog;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\Clock;
use DreamFactory\Core\Alerts\Support\Defaults;
use DreamFactory\Core\Alerts\Support\Delivery;
use DreamFactory\Core\Alerts\Support\DiffStash;
use DreamFactory\Core\Alerts\Support\Links;
use DreamFactory\Core\Alerts\Support\Message;
use DreamFactory\Core\Alerts\Support\Next;
use DreamFactory\Core\Alerts\Support\Place;
use DreamFactory\Core\Alerts\Support\Told;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Events\RoleDeletedEvent;
use DreamFactory\Core\Events\RoleModifiedEvent;
use DreamFactory\Core\Events\ServiceDeletedEvent;
use DreamFactory\Core\Events\ServiceModifiedEvent;
use DreamFactory\Core\Events\UserCreatingEvent;
use DreamFactory\Core\Events\UserDeletedEvent;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Subscribes to DF lifecycle events and dispatches alerts per matching rule.
 *
 * Each handler builds a variable context (incl. the acting user) + a rich
 * default message; dispatch() renders a per-rule custom template when set,
 * else the default. Best-effort delivery.
 */
class AlertEventHandler
{
    /**
     * Public entry point for other packages to fire an alert directly (no DF
     * lifecycle event required). df-agents uses this for agent access requests
     * and agent actions. Best-effort, like every dispatch.
     */
    public static function fire(string $event, string $message, array $context = [], array $meta = []): void
    {
        (new static())->dispatch($event, $message, $context, $meta);
    }

    public function subscribe($events): void
    {
        $events->listen([RoleModifiedEvent::class], static::class . '@onRoleModified');
        $events->listen([RoleDeletedEvent::class], static::class . '@onRoleDeleted');
        $events->listen([ServiceModifiedEvent::class], static::class . '@onServiceModified');
        $events->listen([ServiceDeletedEvent::class], static::class . '@onServiceDeleted');
        $events->listen([UserCreatingEvent::class], static::class . '@onUserCreating');
        $events->listen([UserDeletedEvent::class], static::class . '@onUserDeleted');
    }

    /** Told once the whole change is stored: the access of a role is saved after the role itself. */
    public function onRoleModified(RoleModifiedEvent $e): void
    {
        $tell = fn () => $this->tellRoleModified($e);
        try {
            if (DB::transactionLevel() > 0) {
                DB::afterCommit($tell);

                return;
            }
        } catch (\RuntimeException $ex) {
            // A connection that does not follow its transactions.
        }
        $tell();
    }

    private function tellRoleModified(RoleModifiedEvent $e): void
    {
        $role = $e->role ?? null;
        $id   = is_object($role) ? ($role->id ?? '?') : '?';
        $name = is_object($role) ? ($role->name ?? $id) : '?';
        $active = is_object($role) ? (($role->is_active ?? null) ? 'active' : 'inactive') : '?';
        $created = $this->wasCreated($role);
        $event = $created ? 'system.role.created' : 'system.role.modified';
        $changes = $created ? [] : $this->formatDiff(DiffStash::get(Role::class, is_object($role) ? $role->id : null));
        $lines = $this->summarizeRoleAccess($role);
        $detail = $this->joinDetail([
            $changes ? 'Changed: ' . $this->inline($changes) : '',
            'Access (' . count($lines) . '): ' . (empty($lines) ? 'none' : $this->inline($lines)),
        ]);
        $ctx = $this->ctx($created ? 'Role created' : 'Role edited', "{$name} (id {$id})", $detail);
        $default = ":rotating_light: *df-alerts* — Role *" . ($created ? 'created' : 'modified') . "*: `{$name}` (id {$id}) · {$active}\n"
            . ($changes ? "*Changed:*\n" . implode("\n", $changes) . "\n" : '')
            . '*Access (' . count($lines) . "):*\n" . (empty($lines) ? '• _no service access_' : implode("\n", $lines))
            . $this->footer($ctx);
        if (is_numeric($id) && $link = Links::make()?->role((int) $id)) {
            $ctx['link'] = $link;
            $default .= "\n$link";
        }
        $this->dispatch($event, $default, $ctx, ['role_id' => $id, 'role_name' => $name, 'access' => $lines, 'changes' => $changes], [
            "The role \"$name\" was " . ($created ? 'created' : 'changed') . ($active === 'inactive' ? '. It is switched off' : ''),
            ...($changes ? ['Changed:', ...$changes] : []),
            ...($lines ? ['It may use:', ...$lines] : ['It may use nothing.']),
        ]);
    }

    public function onRoleDeleted(RoleDeletedEvent $e): void
    {
        $role = $e->role ?? null;
        $id   = is_object($role) ? ($role->id ?? '?') : '?';
        $name = is_object($role) ? ($role->name ?? $id) : '?';
        $ctx = $this->ctx('Role deleted', "{$name} (id {$id})", '');
        $default = ":bangbang: *df-alerts* — Role *deleted*: `{$name}` (id {$id})" . $this->footer($ctx);
        $ctx['link'] = (string) Links::make()?->changes();
        $this->dispatch('system.role.deleted', $default, $ctx, ['role_id' => $id, 'role_name' => $name], ["The role \"$name\" was deleted"]);
    }

    public function onServiceModified(ServiceModifiedEvent $e): void
    {
        $svc  = $e->service ?? null;
        $name = is_object($svc) ? ($svc->name ?? '?') : '?';
        $type = is_object($svc) ? ($svc->type ?? '') : '';
        $created = $this->wasCreated($svc);
        $event = $created ? 'system.service.created' : 'system.service.modified';
        $changes = $created ? [] : $this->formatDiff(DiffStash::get(Service::class, is_object($svc) ? $svc->id : null));
        $detail = $this->joinDetail([$type ? "type: {$type}" : '', $changes ? 'Changed: ' . $this->inline($changes) : '']);
        $ctx = $this->ctx($created ? 'Service created' : 'Service modified', $name, $detail);
        $default = ":rotating_light: *df-alerts* — Service *" . ($created ? 'created' : 'modified') . "*: `{$name}`" . ($type ? " ({$type})" : '')
            . ($changes ? "\n*Changed:*\n" . implode("\n", $changes) : '')
            . $this->footer($ctx);
        $id = is_object($svc) ? (int) ($svc->id ?? 0) : 0;
        if ($id && $link = Links::make()?->api($id, (string) $name, (string) $type)) {
            $ctx['link'] = $link;
            $default .= "\n$link";
        }
        $label = $this->labelOf($svc);
        $ctx['label'] = $label ?: $name;
        $this->dispatch($event, $default, $ctx, ['service' => $name, 'changes' => $changes], [
            "The API \"{$ctx['label']}\" was " . ($created ? 'created' : 'changed'),
            ...($label ? ["Name in the address: $name"] : []),
            ...($changes ? ['Changed:', ...$changes] : []),
        ]);
    }

    public function onServiceDeleted(ServiceDeletedEvent $e): void
    {
        $svc  = $e->service ?? null;
        $name = is_object($svc) ? ($svc->name ?? '?') : '?';
        $ctx = $this->ctx('Service deleted', $name, '');
        $default = ":bangbang: *df-alerts* — Service *deleted*: `{$name}`" . $this->footer($ctx);
        $label = $this->labelOf($svc);
        $ctx['label'] = $label ?: $name;
        $ctx['link'] = (string) Links::make()?->changes();
        $this->dispatch('system.service.deleted', $default, $ctx, ['service' => $name], [
            "The API \"{$ctx['label']}\" was deleted",
            ...($label ? ["Name in the address: $name"] : []),
        ]);
    }

    public function onUserCreating(UserCreatingEvent $e): void
    {
        $u = $e->user ?? null;
        $email = is_object($u) ? ($u->email ?? '?') : '?';
        $name  = is_object($u) ? ($u->name ?? $u->first_name ?? $email) : '?';
        $admin = (is_object($u) && ($u->is_sys_admin ?? false)) ? ' *(admin)*' : '';
        $ctx = $this->ctx('User created', $name, $email . trim($admin === '' ? '' : ' (admin)'));
        $default = ":rotating_light: *df-alerts* — User *created*: `{$name}` <{$email}>{$admin}" . $this->footer($ctx);
        $isAdmin = $admin !== '';
        $ctx['link'] = (string) Links::make()?->people($isAdmin);
        $this->dispatch('system.user.created', $default, $ctx, ['email' => $email], [
            ($isAdmin ? 'The administrator' : 'The user') . " \"$name\" was created", "E-mail: $email",
        ]);
    }

    public function onUserDeleted(UserDeletedEvent $e): void
    {
        $u = $e->user ?? null;
        $email = is_object($u) ? ($u->email ?? '?') : '?';
        $name  = is_object($u) ? ($u->name ?? $email) : '?';
        $ctx = $this->ctx('User deleted', $name, $email);
        $default = ":bangbang: *df-alerts* — User *deleted*: `{$name}` <{$email}>" . $this->footer($ctx);
        $ctx['link'] = (string) Links::make()?->changes();
        $this->dispatch('system.user.deleted', $default, $ctx, ['email' => $email], [
            ((is_object($u) && ($u->is_sys_admin ?? false)) ? 'The administrator' : 'The user') . " \"$name\" was deleted",
            "E-mail: $email",
        ]);
    }

    // ---- helpers ----------------------------------------------------------

    /** Build the shared template/context variables for an event. */
    private function ctx(string $eventLabel, string $entity, string $detail): array
    {
        return [
            'event'  => $eventLabel,
            'entity' => $entity,
            'detail' => $detail,
            'actor'  => $this->actor(),
            'time'   => gmdate('Y-m-d H:i:s') . ' UTC',
        ];
    }

    private function footer(array $ctx): string
    {
        return "\n_by {$ctx['actor']} · " . Clock::NOW . '_';
    }

    /** What the interface calls an API, when that is another word than its name. */
    private function labelOf($service): string
    {
        $label = is_object($service) ? trim((string) ($service->label ?? '')) : '';

        return strcasecmp($label, (string) ($service->name ?? '')) === 0 ? '' : $label;
    }

    /**
     * The message for one rule. Channels without markup get the plain words with who did it, when and the link.
     *
     * @param string[] $plain title and lines; empty when another package wrote the text
     */
    private function messageFor(AlertRule $rule, string $event, string $text, array $ctx, array $plain): array
    {
        $now = Carbon::now()->getTimestamp();
        $clock = Clock::of($rule->channel_id ? AlertChannel::find($rule->channel_id) : null);
        $ctx += ['label' => $ctx['entity'] ?? '', 'link' => '', 'next' => Next::afterEvent($event)];
        $ctx['local_time'] = $clock->at($now);
        $ctx['instance'] = (string) Place::name();
        $text = str_replace(Clock::NOW, $clock->at($now, true), $text);
        $severity = (string) $rule->severity;
        $isAgent = !$plain && str_starts_with($event, 'system.agent.');
        if (!$plain && !$isAgent) {
            return [Message::marked(trim(($ctx['event'] ?? '') . ': ' . ($ctx['entity'] ?? '')), $text, $severity), $ctx];
        }
        if ($isAgent) {
            $ctx['link'] = $ctx['link'] ?: (string) Links::make()?->agents();
            $said = Message::marked('', $text, $severity)->plain;
            $plain = explode("\n", preg_replace('/^df-\w+ — /', '', $said) ?? $said);
        }
        $title = array_shift($plain);
        $lines = array_map(fn ($line) => str_replace('`', '', $line), $plain);
        $actor = $ctx['actor'] ?? '';
        $lines[] = ($actor === '' || $actor === 'system' ? 'At ' : "By $actor at ") . $ctx['local_time'];
        if ($ctx['link'] !== '') {
            $lines[] = $ctx['link'];
        }
        $lines[] = $ctx['next'];

        return [Message::marked($title, $text, $severity, implode("\n", [$title, ...$lines])), $ctx];
    }

    /** "• field: `old` → `new`" lines, masking secret-looking fields. */
    private function formatDiff(array $diff): array
    {
        $out = [];
        foreach ($diff as $field => $v) {
            if (preg_match('/password|secret|token|api_key|private_key|salt|credential|dsn|^config$/i', $field)) {
                $out[] = "• {$field}: _changed_";
                continue;
            }
            $out[] = "• {$field}: `" . $this->scalar($v['old']) . "` → `" . $this->scalar($v['new']) . "`";
        }
        return $out;
    }

    private function scalar($v): string
    {
        if (is_null($v)) {
            return '∅';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_array($v)) {
            $s = json_encode($v);
            return strlen($s) > 50 ? substr($s, 0, 50) . '…' : $s;
        }
        $s = (string) $v;
        return strlen($s) > 80 ? substr($s, 0, 80) . '…' : $s;
    }

    /** Collapse "• " bullet lines into one inline string for {{detail}}. */
    private function inline(array $lines): string
    {
        return implode('; ', array_map(fn($l) => ltrim($l, '• '), $lines));
    }

    private function joinDetail(array $parts): string
    {
        return implode(' | ', array_values(array_filter($parts, fn($p) => $p !== '')));
    }

    /** Email of the user who triggered the change (best-effort). */
    private function actor(): string
    {
        try {
            $u = Session::user();
            if ($u && !empty($u->email)) {
                return $u->email;
            }
            $e = session('user.email');
            if ($e) {
                return $e;
            }
        } catch (\Throwable $ex) {
        }
        return 'system';
    }

    /** Replace {{var}} placeholders; unknown vars render empty. */
    public static function renderTemplate(string $tpl, array $vars): string
    {
        return preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', function ($m) use ($vars) {
            return isset($vars[$m[1]]) ? (string) $vars[$m[1]] : '';
        }, $tpl);
    }

    /** RoleModified/ServiceModified fire on create too — detect a fresh insert. */
    private function wasCreated($model): bool
    {
        try {
            if (!empty($model->wasRecentlyCreated)) {
                return true;
            }
            $c = $model->created_at ?? null;
            $u = $model->updated_at ?? null;
            if ($c && $u) {
                return abs($u->getTimestamp() - $c->getTimestamp()) <= 2;
            }
        } catch (\Throwable $e) {
        }
        return false;
    }

    /**
     * Decode a role's service-access entries into readable lines, e.g.
     * "• GET → `* (all services)/*`" — so the alert shows what access changed.
     */
    private function summarizeRoleAccess($role): array
    {
        $lines = [];
        try {
            $id = is_object($role) ? ($role->id ?? null) : null;
            $fresh = $id ? Role::with('role_service_access_by_role_id')->find($id) : null;
            if ($fresh) {
                $accesses = $fresh->getRelation('role_service_access_by_role_id');
            } else {
                $role->load('role_service_access_by_role_id');
                $accesses = $role->getRelation('role_service_access_by_role_id');
            }
            foreach ($accesses as $a) {
                $verbs = VerbsMask::maskToArray((int) $a->verb_mask);
                $svc = $a->service_id
                    ? (optional(Service::find($a->service_id))->name ?? ('service ' . $a->service_id))
                    : '* (all services)';
                $comp = $a->component ?: '*';
                $lines[] = '• ' . (implode(', ', $verbs) ?: 'NONE') . ' → `' . $svc . '/' . $comp . '`';
            }
        } catch (\Throwable $ex) {
        }
        return array_values(array_unique($lines));
    }

    protected function dispatch(string $event, string $defaultText, array $ctx = [], array $meta = [], array $plain = []): void
    {
        if (!config('alerts.enabled', true)) {
            return;
        }
        Defaults::ensure();

        $rules = AlertRule::where('is_active', true)->get()
            ->filter(fn($r) => self::matches((string) $r->event_pattern, $event));

        $told = new Told();
        // One finding: the event itself.
        $findings = [['subject' => $event, 'fired' => 0, 'seen' => 0]];
        foreach (Told::inOrder($rules) as $rule) {
            $this->deliver($rule, $event, $findings, fn () => $this->messageFor(
                $rule,
                $event,
                $defaultText,
                $ctx,
                $plain
            ), $meta, $told);
        }
    }

    /**
     * Sends what one rule found to its channel and records it. An address that
     * another rule has told the same is left out (see Told); the log then names
     * that rule.
     *
     * @param array    $findings what happened, see Told
     * @param \Closure $write    the message about some of the findings, and the variables for the rule's own
     *                           template, which replaces the text: fn (array $findings): array{Message, array}
     * @param array    $meta     recorded with the message in the alert log
     * @return string sent, failed, skipped (no address or switched off), throttled, or told when others said it all
     */
    public function deliver(AlertRule $rule, string $event, array $findings, \Closure $write, array $meta, Told $told): string
    {
        $compose = function (array $findings) use ($rule, $write): Message {
            [$message, $ctx] = $write($findings);
            $template = is_array($rule->template) ? $rule->template['message'] ?? null : null;
            if ($template === null || $template === '') {
                return $message;
            }

            return Message::marked($message->title, self::renderTemplate(
                $template,
                $ctx + ['severity' => (string) $rule->severity]
            ), (string) $rule->severity);
        };

        $window = (int) ($rule->rate_limit_seconds ?? 0);
        if ($window > 0) {
            $recent = AlertLog::where('rule_id', $rule->id)
                ->where('event_name', $event)
                ->where('status', 'sent')
                ->where('created_at', '>=', now()->subSeconds($window))
                ->exists();
            if ($recent) {
                $this->record($rule->id, $rule->channel_id, $event, $write($findings)[0]->text, $meta, 'throttled', null, null);

                return 'throttled';
            }
        }

        $channel = $rule->channel_id ? AlertChannel::find($rule->channel_id) : null;
        $type    = $channel ? (string) $channel->type : 'webhook';
        $config  = $channel ? ($channel->config ?? []) : ['url' => config('alerts.webhook_url')];
        $active  = $channel ? (bool) $channel->is_active : true;
        if (!$active || !Delivery::hasAddress($type, $config)) {
            $this->record($rule->id, $channel?->id, $event, $compose($findings)->text,
                $meta + ['skipped' => Delivery::hasAddress($type, $config) ? AlertLog::CHANNEL_OFF : AlertLog::NOBODY], 'skipped', null, null);

            return 'skipped';
        }

        $rank = Told::rank($rule->severity);
        $addresses = Told::addresses($type, $config);
        [$left, $by] = $told->untold(array_keys($addresses), $event, $findings, $rank);
        // Recipients who miss the same get one message.
        $parts = [];
        foreach (array_filter($left) as $address => $missing) {
            $parts[serialize(array_column($missing, 'subject'))][$address] = $missing;
        }

        $results = $texts = [];
        foreach ($parts as $part) {
            $to = array_keys($part);
            $missing = reset($part);
            $message = $compose($missing);
            $texts[count($missing)] ??= $message->text;
            $result = $told->failure($event, $type, $to, $config);
            if ($result === null) {
                $result = Delivery::send($type, $type === 'email'
                    ? ['recipients' => array_map(fn ($a) => $addresses[$a]['recipients'][0], $to)] + $config
                    : $config, $message);
                $result->arrived
                    ? $told->note($to, $event, $missing, (int) $rule->id, $rank)
                    : $told->noteFailure($event, $type, $to, $config, $result);
            }
            $results[] = $result;
        }

        $note = null;
        // What this rule told itself, in a run that was cut short, needs no word.
        $by = array_values(array_diff($by, [(int) $rule->id]));
        if (!$results && !$by) {
            return 'told';
        }
        if ($by) {
            $meta['with_rule_ids'] = $by;
            $note = $this->toldWith($by, (bool) $results);
        }
        if (!$results) {
            $this->record($rule->id, $channel?->id, $event, $compose($findings)->text, $meta, 'sent', null, $note);

            return 'told';
        }

        $result = Delivery::together($results);
        if ($channel) {
            $result->noteOn($channel);
        }
        if (!$result->arrived) {
            Log::warning('[df-alerts] delivery failed: ' . $result->error);
        }
        $status = $result->arrived ? 'sent' : 'failed';
        krsort($texts);
        $error = trim("$result->error $note") ?: null;
        $this->record($rule->id, $channel?->id, $event, reset($texts), $meta, $status, $result->code, $error);

        return $status;
    }

    /** "In the message of the rule "Key changes"." */
    private function toldWith(array $ids, bool $partly): string
    {
        $names = AlertRule::whereIn('id', $ids)->orderBy('id')->pluck('name')
            ->map(fn ($name) => '"' . mb_strimwidth((string) $name, 0, 80, '…') . '"')->all();
        if (!$names) {
            return ($partly ? 'Partly in' : 'In') . ' the message of another rule.';
        }

        return ($partly ? 'Partly in' : 'In') . ' the message of the rule' . (count($names) === 1 ? ' ' : 's ')
            . implode(', ', $names) . '.';
    }

    private function record($ruleId, $channelId, string $event, string $text, array $meta, string $status, $code, $error): void
    {
        try {
            AlertLog::create([
                'rule_id'       => $ruleId,
                'channel_id'    => $channelId,
                'event_name'    => $event,
                'payload_sent'  => json_encode(['text' => $text] + $meta),
                'status'        => $status,
                'response_code' => $code,
                'error_message' => $error,
            ]);
        } catch (\Throwable $ex) {
        }
    }

    /** Glob-style match: supports '*' wildcards in the event_pattern. */
    public static function matches(string $pattern, string $event): bool
    {
        $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';
        return (bool) preg_match($regex, $event);
    }
}
