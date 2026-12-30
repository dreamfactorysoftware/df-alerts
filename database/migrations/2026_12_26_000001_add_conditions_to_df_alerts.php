<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the last delivery of a channel went, and what the minute check remembers
 * between two runs (see Support\State).
 *
 * up() skips what is already there, so it can be run again after it was
 * interrupted.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('alert_channels')) {
            foreach (['last_test_at', 'last_ok', 'last_error'] as $name) {
                if (Schema::hasColumn('alert_channels', $name)) {
                    continue;
                }
                Schema::table('alert_channels', function (Blueprint $t) use ($name) {
                    match ($name) {
                        'last_test_at' => $t->dateTime($name)->nullable(),
                        'last_ok'      => $t->boolean($name)->nullable(),
                        'last_error'   => $t->string($name, 300)->nullable(),
                    };
                });
            }
        }

        if (!Schema::hasTable('alert_state')) {
            Schema::create('alert_state', function (Blueprint $t) {
                $t->id();
                // 0 for the package itself
                $t->unsignedBigInteger('rule_id');
                // what the alert was about: "app:4", "api:claims"
                $t->string('subject', 191);
                $t->string('what', 64)->nullable();
                $t->unsignedBigInteger('last_id')->nullable();
                $t->dateTime('fired_at')->nullable();
                $t->dateTime('seen_at')->nullable();
                $t->dateTime('busy_until')->nullable();

                $t->unique(['rule_id', 'subject'], 'alert_state_rule_subject_unique');
            });
        }
        if (!Schema::hasIndex('alert_state', ['rule_id', 'subject'], 'unique')) {
            Schema::table('alert_state', fn (Blueprint $t) => $t->unique(['rule_id', 'subject'], 'alert_state_rule_subject_unique'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_state');
        foreach (['last_test_at', 'last_ok', 'last_error'] as $name) {
            if (Schema::hasTable('alert_channels') && Schema::hasColumn('alert_channels', $name)) {
                Schema::table('alert_channels', fn (Blueprint $t) => $t->dropColumn($name));
            }
        }
    }
};
