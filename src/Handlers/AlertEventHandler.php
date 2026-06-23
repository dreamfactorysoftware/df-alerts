<?php

namespace DreamFactory\Core\Alerts\Handlers;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertLog;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\Defaults;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Events\RoleDeletedEvent;
use DreamFactory\Core\Events\RoleModifiedEvent;
use DreamFactory\Core\Events\ServiceDeletedEvent;
use DreamFactory\Core\Events\ServiceModifiedEvent;
use DreamFactory\Core\Events\UserCreatingEvent;
use DreamFactory\Core\Events\UserDeletedEvent;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\Service;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Log;

/**
 * Subscribes to DF lifecycle events and dispatches alerts per matching rule.
 * Best-effort delivery — a slow/broken channel must never break the
 * originating API operation.
 */
class AlertEventHandler
{
    public function subscribe($events): void
    {
        $events->listen([RoleModifiedEvent::class], static::class . '@onRoleModified');
        $events->listen([RoleDeletedEvent::class], static::class . '@onRoleDeleted');
        $events->listen([ServiceModifiedEvent::class], static::class . '@onServiceModified');
        $events->listen([ServiceDeletedEvent::class], static::class . '@onServiceDeleted');
        $events->listen([UserCreatingEvent::class], static::class . '@onUserCreating');
        $events->listen([UserDeletedEvent::class], static::class . '@onUserDeleted');
    }

    public function onUserCreating(UserCreatingEvent $e): void
    {
        $u = $e->user ?? null;
        $email = is_object($u) ? ($u->email ?? '?') : '?';
        $name  = is_object($u) ? ($u->name ?? $u->first_name ?? $email) : '?';
        $admin = (is_object($u) && ($u->is_sys_admin ?? false)) ? ' *(admin)*' : '';
        $text = ":rotating_light: *df-alerts* — User *created*: `{$name}` <{$email}>{$admin}\n_at " . gmdate('Y-m-d H:i:s') . " UTC_";
        $this->dispatch('system.user.created', $text, ['email' => $email]);
    }

    public function onUserDeleted(UserDeletedEvent $e): void
    {
        $u = $e->user ?? null;
        $email = is_object($u) ? ($u->email ?? '?') : '?';
        $name  = is_object($u) ? ($u->name ?? $email) : '?';
        $text = ":bangbang: *df-alerts* — User *deleted*: `{$name}` <{$email}>\n_at " . gmdate('Y-m-d H:i:s') . " UTC_";
        $this->dispatch('system.user.deleted', $text, ['email' => $email]);
    }

    public function onRoleModified(RoleModifiedEvent $e): void
    {
        $role = $e->role ?? null;
        $id   = is_object($role) ? ($role->id ?? '?') : '?';
        $name = is_object($role) ? ($role->name ?? $id) : '?';
        $active = is_object($role) ? (($role->is_active ?? null) ? 'active' : 'inactive') : '?';
        $created = $this->wasCreated($role);
        $verb  = $created ? 'created' : 'modified';
        $event = $created ? 'system.role.created' : 'system.role.modified';
        $access = $this->summarizeRoleAccess($role);
        $text = ":rotating_light: *df-alerts* — Role *{$verb}*: `{$name}` (id {$id}) · {$active}\n"
            . "*Access (" . count($access) . "):*\n" . (empty($access) ? '• _no service access_' : implode("\n", $access))
            . "\n_at " . gmdate('Y-m-d H:i:s') . " UTC_";
        $this->dispatch($event, $text, ['role_id' => $id, 'role_name' => $name, 'access' => $access]);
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
            // fall through
        }
        return false;
    }

    public function onRoleDeleted(RoleDeletedEvent $e): void
    {
        $role = $e->role ?? null;
        $id   = is_object($role) ? ($role->id ?? '?') : '?';
        $name = is_object($role) ? ($role->name ?? $id) : '?';
        $text = ":bangbang: *df-alerts* — Role *deleted*: `{$name}` (id {$id})\n_at " . gmdate('Y-m-d H:i:s') . " UTC_";
        $this->dispatch('system.role.deleted', $text, ['role_id' => $id, 'role_name' => $name]);
    }

    public function onServiceModified(ServiceModifiedEvent $e): void
    {
        $svc  = $e->service ?? null;
        $name = is_object($svc) ? ($svc->name ?? '?') : '?';
        $type = is_object($svc) ? ($svc->type ?? '') : '';
        $created = $this->wasCreated($svc);
        $verb  = $created ? 'created' : 'modified';
        $event = $created ? 'system.service.created' : 'system.service.modified';
        $text = ":rotating_light: *df-alerts* — Service *{$verb}*: `{$name}`" . ($type ? " ({$type})" : '') . "\n_at " . gmdate('Y-m-d H:i:s') . " UTC_";
        $this->dispatch($event, $text, ['service' => $name]);
    }

    public function onServiceDeleted(ServiceDeletedEvent $e): void
    {
        $svc  = $e->service ?? null;
        $name = is_object($svc) ? ($svc->name ?? '?') : '?';
        $text = ":bangbang: *df-alerts* — Service *deleted*: `{$name}`\n_at " . gmdate('Y-m-d H:i:s') . " UTC_";
        $this->dispatch('system.service.deleted', $text, ['service' => $name]);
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
            // Fresh query so access saved during this request is reflected.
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
            // relation unavailable — fall back to no detail
        }
        return array_values(array_unique($lines));
    }

    protected function dispatch(string $event, string $text, array $meta = []): void
    {
        if (!config('alerts.enabled', true)) {
            return;
        }
        Defaults::ensure();

        $rules = AlertRule::where('is_active', true)->get()
            ->filter(fn($r) => self::matches((string) $r->event_pattern, $event));

        foreach ($rules as $rule) {
            // Rate limit: skip if this rule already delivered the same event
            // within its window (0 = no limit). Logged as 'throttled'.
            $window = (int) ($rule->rate_limit_seconds ?? 0);
            if ($window > 0) {
                $recent = AlertLog::where('rule_id', $rule->id)
                    ->where('event_name', $event)
                    ->where('status', 'sent')
                    ->where('created_at', '>=', now()->subSeconds($window))
                    ->exists();
                if ($recent) {
                    try {
                        AlertLog::create([
                            'rule_id'      => $rule->id,
                            'channel_id'   => $rule->channel_id,
                            'event_name'   => $event,
                            'payload_sent' => json_encode(['text' => $text] + $meta),
                            'status'       => 'throttled',
                        ]);
                    } catch (\Throwable $ex) {
                    }
                    continue;
                }
            }

            $channel = $rule->channel_id ? AlertChannel::find($rule->channel_id) : null;
            $url     = $channel ? ($channel->config['url'] ?? null) : config('alerts.webhook_url');
            $active  = $channel ? (bool) $channel->is_active : true;

            $status = 'skipped';
            $code   = null;
            $error  = null;

            if ($active && !empty($url)) {
                try {
                    $resp   = (new Client(['timeout' => 5]))->post($url, ['json' => ['text' => $text]]);
                    $code   = $resp->getStatusCode();
                    $status = $code < 300 ? 'sent' : 'failed';
                } catch (\Throwable $ex) {
                    $status = 'failed';
                    $error  = $ex->getMessage();
                    Log::warning('[df-alerts] delivery failed: ' . $ex->getMessage());
                }
            }

            try {
                AlertLog::create([
                    'rule_id'       => $rule->id,
                    'channel_id'    => $channel?->id,
                    'event_name'    => $event,
                    'payload_sent'  => json_encode(['text' => $text] + $meta),
                    'status'        => $status,
                    'response_code' => $code,
                    'error_message' => $error,
                ]);
            } catch (\Throwable $ex) {
                // best-effort
            }
        }
    }

    /** Glob-style match: supports '*' wildcards in the event_pattern. */
    public static function matches(string $pattern, string $event): bool
    {
        $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';
        return (bool) preg_match($regex, $event);
    }
}
