<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('alert_channels')) {
            Schema::create('alert_channels', function (Blueprint $t) {
                $t->id();
                $t->string('name');
                $t->string('type')->default('webhook'); // slack|webhook|email|telegram|teams|pagerduty
                $t->json('config')->nullable();          // url, headers, token, ...
                $t->boolean('is_active')->default(true);
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('alert_rules')) {
            Schema::create('alert_rules', function (Blueprint $t) {
                $t->id();
                $t->string('name');
                // Free-form human/LLM-authored rule description — overflows varchar(255).
                $t->text('description')->nullable();
                $t->string('event_pattern');              // wildcards, e.g. system.role.*
                $t->json('conditions')->nullable();
                $t->unsignedBigInteger('channel_id')->nullable();
                $t->json('template')->nullable();
                $t->unsignedInteger('rate_limit_seconds')->default(60);
                $t->boolean('digest_mode')->default(false);
                $t->string('severity')->default('info');  // info|warning|critical
                $t->boolean('is_active')->default(true);
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('alert_log')) {
            Schema::create('alert_log', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('rule_id')->nullable();
                $t->unsignedBigInteger('channel_id')->nullable();
                $t->string('event_name');
                $t->json('payload_sent')->nullable();
                $t->string('status')->default('sent');    // sent|failed|throttled|skipped
                $t->integer('response_code')->nullable();
                $t->text('error_message')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_log');
        Schema::dropIfExists('alert_rules');
        Schema::dropIfExists('alert_channels');
    }
};
