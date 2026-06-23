<?php

namespace DreamFactory\Core\Alerts\Support;

/**
 * Captures field-level changes (old -> new) during a model's `updating` event,
 * where both the original and dirty values are still available, and stashes
 * them for the request so the post-save alert handler can report the diff.
 */
class DiffStash
{
    /** @var array<string, array<string, array{old: mixed, new: mixed}>> */
    private static array $store = [];

    private const SKIP = ['updated_at', 'created_at', 'last_modified_date', 'last_login_date', 'last_modified_by_id'];

    public static function capture($model): void
    {
        try {
            $diff = [];
            foreach ($model->getDirty() as $field => $new) {
                if (in_array($field, self::SKIP, true)) {
                    continue;
                }
                $old = $model->getOriginal($field);
                if ($old === $new) {
                    continue;
                }
                $diff[$field] = ['old' => $old, 'new' => $new];
            }
            if ($diff) {
                self::$store[self::key(get_class($model), $model->getKey())] = $diff;
            }
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /** @return array<string, array{old: mixed, new: mixed}> */
    public static function get(string $class, $id): array
    {
        return self::$store[self::key($class, $id)] ?? [];
    }

    private static function key(string $class, $id): string
    {
        return $class . '#' . ($id ?? '?');
    }
}
