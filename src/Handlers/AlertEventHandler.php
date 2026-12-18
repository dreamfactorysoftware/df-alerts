<?php

namespace DreamFactory\Core\Alerts\Handlers;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertLog;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use DreamFactory\Core\Alerts\Support\Defaults;
use DreamFactory\Core\Alerts\Support\DiffStash;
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

    public function onRoleModified(RoleModifiedEvent $e): void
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
        $this->dispatch($event, $default, $ctx, ['role_id' => $id, 'role_name' => $name, 'access' => $lines, 'changes' => $changes]);
    }

    public function onRoleDeleted(RoleDeletedEvent $e): void
    {
        $role = $e->role ?? null;
        $id   = is_object($role) ? ($role->id ?? '?') : '?';
        $name = is_object($role) ? ($role->name ?? $id) : '?';
        $ctx = $this->ctx('Role deleted', "{$name} (id {$id})", '');
        $default = ":bangbang: *df-alerts* — Role *deleted*: `{$name}` (id {$id})" . $this->footer($ctx);
        $this->dispatch('system.role.deleted', $default, $ctx, ['role_id' => $id, 'role_name' => $name]);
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
        $this->dispatch($event, $default, $ctx, ['service' => $name, 'changes' => $changes]);
    }

    public function onServiceDeleted(ServiceDeletedEvent $e): void
    {
        $svc  = $e->service ?? null;
        $name = is_object($svc) ? ($svc->name ?? '?') : '?';
        $ctx = $this->ctx('Service deleted', $name, '');
        $default = ":bangbang: *df-alerts* — Service *deleted*: `{$name}`" . $this->footer($ctx);
        $this->dispatch('system.service.deleted', $default, $ctx, ['service' => $name]);
    }

    public function onUserCreating(UserCreatingEvent $e): void
    {
        $u = $e->user ?? null;
        $email = is_object($u) ? ($u->email ?? '?') : '?';
        $name  = is_object($u) ? ($u->name ?? $u->first_name ?? $email) : '?';
        $admin = (is_object($u) && ($u->is_sys_admin ?? false)) ? ' *(admin)*' : '';
        $ctx = $this->ctx('User created', $name, $email . trim($admin === '' ? '' : ' (admin)'));
        $default = ":rotating_light: *df-alerts* — User *created*: `{$name}` <{$email}>{$admin}" . $this->footer($ctx);
        $this->dispatch('system.user.created', $default, $ctx, ['email' => $email]);
    }

    public function onUserDeleted(UserDeletedEvent $e): void
    {
        $u = $e->user ?? null;
        $email = is_object($u) ? ($u->email ?? '?') : '?';
        $name  = is_object($u) ? ($u->name ?? $email) : '?';
        $ctx = $this->ctx('User deleted', $name, $email);
        $default = ":bangbang: *df-alerts* — User *deleted*: `{$name}` <{$email}>" . $this->footer($ctx);
        $this->dispatch('system.user.deleted', $default, $ctx, ['email' => $email]);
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
        return "\n_by {$ctx['actor']} · {$ctx['time']}_";
    }

    /** "• field: `old` → `new`" lines, masking secret-looking fields. */
    private function formatDiff(array $diff): array
    {
        $out = [];
        foreach ($diff as $field => $v) {
            if (preg_match('/password|secret|token|api_key|private_key|salt/i', $field)) {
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

    protected function dispatch(string $event, string $defaultText, array $ctx = [], array $meta = []): void
    {
        if (!config('alerts.enabled', true)) {
            return;
        }
        Defaults::ensure();

        $rules = AlertRule::where('is_active', true)->get()
            ->filter(fn($r) => self::matches((string) $r->event_pattern, $event));

        foreach ($rules as $rule) {
            $window = (int) ($rule->rate_limit_seconds ?? 0);
            if ($window > 0) {
                $recent = AlertLog::where('rule_id', $rule->id)
                    ->where('event_name', $event)
                    ->where('status', 'sent')
                    ->where('created_at', '>=', now()->subSeconds($window))
                    ->exists();
                if ($recent) {
                    $this->record($rule->id, $rule->channel_id, $event, $defaultText, $meta, 'throttled', null, null);
                    continue;
                }
            }

            $channel = $rule->channel_id ? AlertChannel::find($rule->channel_id) : null;
            $url     = $channel ? ($channel->config['url'] ?? null) : config('alerts.webhook_url');
            $active  = $channel ? (bool) $channel->is_active : true;

            // Per-rule custom template, else the rich default.
            $tplArr = is_array($rule->template) ? $rule->template : [];
            $tpl    = $tplArr['message'] ?? null;
            $text   = ($tpl !== null && $tpl !== '')
                ? self::renderTemplate($tpl, $ctx + ['severity' => (string) $rule->severity])
                : $defaultText;

            $status = 'skipped';
            $code   = null;
            $error  = null;
            if ($active && !empty($url)) {
                try {
                    $resp   = ChannelWebhook::post($url, ['text' => $text]);
                    $code   = $resp->getStatusCode();
                    $status = $code < 300 ? 'sent' : 'failed';
                } catch (\Throwable $ex) {
                    $status = 'failed';
                    $error  = $ex->getMessage();
                    Log::warning('[df-alerts] delivery failed: ' . $ex->getMessage());
                }
            }
            $this->record($rule->id, $channel?->id, $event, $text, $meta, $status, $code, $error);
        }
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
