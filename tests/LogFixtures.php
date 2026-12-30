<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use DreamFactory\Core\Alerts\Support\ServerHealth;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The logs of df-agents and df-system, some keys and APIs, and a receiver that keeps what it is sent. */
trait LogFixtures
{
    protected array $sent = [];

    /** Response, exception or null for "always 200". */
    protected function receiver(mixed ...$answers): void
    {
        $this->sent = [];
        $stack = HandlerStack::create($answers ? new MockHandler($answers) : fn () => \GuzzleHttp\Promise\Create::promiseFor(new Response(200, [], 'ok')));
        $stack->push(Middleware::history($this->sent));
        ChannelWebhook::$handler = $stack;
    }

    protected function payload(int $i = 0): array
    {
        return json_decode((string) $this->sent[$i]['request']->getBody(), true);
    }

    /** What was sent, without the last line, which says what to do. */
    protected function texts(): array
    {
        return array_map(fn ($i) => preg_replace('/\nNext: [^\n]+$/D', '', $this->payload($i)['text'] ?? ''), array_keys($this->sent));
    }

    /** That line of each message, null where there is none. */
    protected function advice(): array
    {
        return array_map(
            fn ($i) => preg_match('/\nNext: ([^\n]+)$/D', $this->payload($i)['text'] ?? '', $m) ? $m[1] : null,
            array_keys($this->sent)
        );
    }

    protected function createLogs(): void
    {
        ServerHealth::$read = fn () => ['checks' => []];
        Schema::create('agent_activity_ledger', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('app_id')->nullable();
            $t->unsignedInteger('user_id')->nullable();
            $t->string('service_name', 128)->index();
            $t->string('resource', 512)->nullable();
            $t->string('table_name', 256)->nullable();
            $t->string('verb', 12);
            $t->unsignedSmallInteger('status_code');
            $t->timestamp('occurred_at')->useCurrent()->index();
            $t->string('outcome', 16)->nullable();
            $t->string('reason', 32)->nullable();
            $t->string('error', 300)->nullable();
            $t->string('client_ip', 45)->nullable();
            $t->string('caller', 80)->nullable();
            $t->boolean('console')->nullable();
            $t->index(['outcome', 'id'], 'ledger_outcome_id');
            $t->index(['app_id', 'id'], 'ledger_app_id');
        });
        Schema::create('system_change_log', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->dateTime('at')->index();
            $t->string('actor')->nullable();
            $t->string('via')->nullable();
            $t->string('record_type', 16);
            $t->string('record_id', 191)->nullable();
            $t->string('record_name')->nullable();
            $t->string('action', 8);
            $t->text('changes');
        });
        Schema::create('app_old_key', function (Blueprint $t) {
            $t->id();
            $t->char('digest', 64);
            $t->unsignedInteger('app_id');
            $t->string('name', 80);
        });
    }

    protected function createKeysAndApis(): void
    {
        foreach (['app' => [1 => 'admin', 4 => 'Claims dashboard', 5 => 'Night batch', 9 => 'agent:2'],
                  'service' => [10 => 'Claims', 11 => 'lending']] as $table => $names) {
            Schema::create($table, function (Blueprint $t) {
                $t->unsignedInteger('id')->primary();
                $t->string('name');
            });
            foreach ($names as $id => $name) {
                DB::table($table)->insert(['id' => $id, 'name' => $name]);
            }
        }
    }

    /** $ago seconds before now */
    protected function call(int $ago, array $row, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            DB::table('agent_activity_ledger')->insert($row + [
                'app_id' => 4, 'service_name' => 'claims', 'table_name' => 'members', 'verb' => 'GET', 'status_code' => 200,
                'outcome' => 'ok', 'occurred_at' => Carbon::now()->subSeconds($ago)->format('Y-m-d H:i:s'),
                'caller' => 'Claims dashboard', 'console' => false,
            ]);
        }
    }

    protected function refusedCall(int $ago, string $reason, array $row = [], int $times = 1): void
    {
        $this->call($ago, $row + ['status_code' => 401, 'outcome' => 'refused', 'reason' => $reason], $times);
    }

    protected function failedCall(int $ago, array $row = [], int $times = 1): void
    {
        $this->call($ago, $row + ['status_code' => 500, 'outcome' => 'failed'], $times);
    }

    protected function change(int $ago, array $changes, array $row = []): void
    {
        DB::table('system_change_log')->insert($row + [
            'at' => gmdate('Y-m-d H:i:s', Carbon::now()->getTimestamp() - $ago), 'actor' => 'Test Admin',
            'record_type' => 'key', 'record_id' => '4', 'record_name' => 'Claims dashboard', 'action' => 'changed',
            'changes' => json_encode($changes),
        ]);
    }

    /** The address of the server, as the admin interface stores it. */
    protected function serverAddress(mixed $origin): void
    {
        if (!Schema::hasTable('system_custom')) {
            Schema::create('system_custom', function (Blueprint $t) {
                $t->string('name')->primary();
                $t->text('value')->nullable();
            });
            Schema::table('service', fn (Blueprint $t) => $t->string('type')->nullable());
        }
        DB::table('system_custom')->updateOrInsert(['name' => 'ui_server_address'],
            ['value' => json_encode(['version' => 1, 'origin' => $origin], JSON_UNESCAPED_SLASHES)]);
    }

    protected function channel(string $type = 'webhook', array $config = []): AlertChannel
    {
        return AlertChannel::create(['name' => 'Ops', 'type' => $type, 'is_active' => true,
            'config' => $config + ['url' => 'https://93.184.216.34/hook']]);
    }

    /** A rule that was made $ago seconds before now. */
    protected function rule(string $event, array $conditions = [], int $ago = 86400 * 7): AlertRule
    {
        $rule = new AlertRule(['name' => $event, 'event_pattern' => $event, 'conditions' => $conditions ?: null,
            'channel_id' => $this->channel()->id, 'severity' => 'warning', 'rate_limit_seconds' => 0, 'is_active' => true]);
        $rule->created_at = Carbon::now()->subSeconds($ago);
        $rule->save();

        return $rule;
    }

    protected function later(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }
}
