<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertRule;
use Illuminate\Database\Eloquent\Model;

/**
 * Puts what people change on channels and rules into the change log of the
 * server (df-system), where it has one. Addresses that are a key at the same
 * time, webhook URLs and integration keys, are only named.
 */
final class Changes
{
    public const CHANNEL = 'alert_channel';
    public const RULE = 'alert_rule';

    private const LOG = 'DreamFactory\Core\System\Components\ChangeLog';
    private const SECRET = ['url', 'routing_key'];

    /** What is recorded of a channel or rule as it is now; [] for none. */
    public static function of(?Model $model): array
    {
        if ($model instanceof AlertChannel) {
            $config = (array) $model->config;
            $recipients = array_filter((array) ($config['recipients'] ?? []), 'is_string');

            return [
                'name'        => $model->name,
                'type'        => $model->type,
                'is_active'   => (bool) $model->is_active,
                'recipients'  => $recipients ? implode(', ', $recipients) : null,
                'service_id'  => $config['service_id'] ?? null,
                'from'        => $config['from'] ?? null,
                'timezone'    => $config['timezone'] ?? null,
                'url'         => $config['url'] ?? null,
                'routing_key' => $config['routing_key'] ?? null,
            ];
        }
        if ($model instanceof AlertRule) {
            $conditions = array_intersect_key((array) $model->conditions, array_flip(['count', 'minutes', 'app_id', 'service_id']));

            return [
                'name'               => $model->name,
                'event_pattern'      => $model->event_pattern,
                'channel'            => $model->channel_id ? AlertChannel::whereKey($model->channel_id)->value('name') : null,
                'severity'           => $model->severity,
                'rate_limit_seconds' => (int) $model->rate_limit_seconds,
                'template_message'   => is_array($model->template) ? $model->template['message'] ?? null : null,
                'is_active'          => (bool) $model->is_active,
            ] + $conditions;
        }

        return [];
    }

    public static function created(Model $model): void
    {
        self::record($model, 'created', [], self::of($model));
    }

    /** @param array $before of() before the change; nothing is recorded when it is the same as now */
    public static function changed(Model $model, array $before): void
    {
        self::record($model, 'changed', $before, self::of($model));
    }

    /** @param array $before of() before it was deleted */
    public static function deleted(Model $model, array $before): void
    {
        self::record($model, 'deleted', $before, []);
    }

    private static function record(Model $model, string $action, array $before, array $after): void
    {
        if (!class_exists(self::LOG)) {
            return;
        }
        $lines = [];
        foreach ($before + $after as $field => $any) {
            [$old, $new] = [$before[$field] ?? null, $after[$field] ?? null];
            if ($old !== $new) {
                $lines[] = ['field' => $field, 'old' => $old, 'new' => $new] + (in_array($field, self::SECRET, true) ? ['secret' => true] : []);
            }
        }
        (self::LOG)::record(
            $model instanceof AlertChannel ? self::CHANNEL : self::RULE,
            $model->getKey(),
            (string) ($after['name'] ?? $before['name'] ?? ''),
            $action,
            $lines
        );
    }
}
