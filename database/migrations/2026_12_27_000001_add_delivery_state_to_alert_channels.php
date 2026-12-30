<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a channel last delivered a message, when and since when it fails, and
 * which mail server was used.
 *
 * up() skips what is already there, so it can be run again after it was
 * interrupted.
 */
return new class extends Migration {
    private const TIMES = ['last_delivered_at', 'last_failed_at', 'failing_since'];

    public function up(): void
    {
        if (!Schema::hasTable('alert_channels')) {
            return;
        }
        foreach ([...self::TIMES, 'last_server'] as $name) {
            if (!Schema::hasColumn('alert_channels', $name)) {
                Schema::table('alert_channels', function (Blueprint $t) use ($name) {
                    $name === 'last_server' ? $t->text($name)->nullable() : $t->dateTime($name)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach ([...self::TIMES, 'last_server'] as $name) {
            if (Schema::hasTable('alert_channels') && Schema::hasColumn('alert_channels', $name)) {
                Schema::table('alert_channels', fn (Blueprint $t) => $t->dropColumn($name));
            }
        }
    }
};
