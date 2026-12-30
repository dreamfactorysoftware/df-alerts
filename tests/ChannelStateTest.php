<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Http\Controllers\AlertsController;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use DreamFactory\Core\Alerts\Support\Changes;
use DreamFactory\Core\Alerts\Support\Check;
use DreamFactory\Core\Alerts\Support\Conditions;
use DreamFactory\Core\Alerts\Support\Mail;
use DreamFactory\Core\Alerts\Support\ServerHealth;
use DreamFactory\Core\Alerts\Support\State;
use DreamFactory\Core\Models\Service;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Whether messages of a channel arrive, problems of the server, and who a failing API concerns. */
class ChannelStateTest extends TestCase
{
    use LogFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness([], [], true);
        Carbon::setTestNow(Carbon::parse('2026-12-25 20:00:30', 'UTC'));
        $this->createLogs();
        $this->createKeysAndApis();
        $this->receiver();
        State::seeded();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ChannelWebhook::$handler = null;
        ServerHealth::$read = null;
        parent::tearDown();
    }

    private function state(): array
    {
        $row = json_decode((new AlertsController())->channels()->getContent(), true)['resource'][0];

        return array_intersect_key($row, array_flip(['state', 'last_delivered_at', 'last_failed_at', 'failing_since', 'last_server', 'waiting']));
    }

    private function test(int $id): array
    {
        return json_decode((new AlertsController())->testChannel(new Request(), $id)->getContent(), true);
    }

    public function testWhenAMessageArrivedLastAndSinceWhenTheyFail(): void
    {
        $rule = $this->rule(Conditions::STOPPED_CALLED);
        $none = ['state' => 'untried', 'last_delivered_at' => null, 'last_failed_at' => null, 'failing_since' => null, 'last_server' => null, 'waiting' => 0];
        $this->assertSame($none, $this->state());

        $answer = $this->test($rule->channel_id);
        $first = $this->state();
        $this->assertSame('delivers', $first['state']);
        $this->assertNotNull($first['last_delivered_at']);
        $this->assertSame($first, $answer['channel']);

        $this->receiver(new Response(500), new Response(500), new Response(200));
        $this->refusedCall(10, 'key_off');
        Check::run();
        $failed = $this->state();
        $this->assertSame(['fails', $first['last_delivered_at'], 1], [$failed['state'], $failed['last_delivered_at'], $failed['waiting']]);
        $this->assertSame($failed['last_failed_at'], $failed['failing_since']);

        DB::table('alert_channels')->update(['failing_since' => '2026-12-25 19:00:00']);
        $this->assertSame('2026-12-25 19:00:00', $this->test($rule->channel_id)['channel']['failing_since'], 'the first of them');
        $this->assertSame(['delivers', null], array_values(array_intersect_key($this->test($rule->channel_id)['channel'], ['state' => 1, 'failing_since' => 1])));
    }

    public function testBeforeTheTimesWereKeptTheLogKnowsThem(): void
    {
        $rule = $this->rule(Conditions::STOPPED_CALLED);
        DB::table('alert_channels')->update(['last_ok' => false, 'last_error' => 'x', 'created_at' => '2026-12-25 09:00:00']);
        foreach (['2026-12-25 10:00:00' => ['sent', null], '2026-12-25 11:00:00' => ['sent', 'In the message of the rule "A".'], '2026-12-25 12:00:00' => ['failed', 'x']] as $at => [$status, $error]) {
            DB::table('alert_log')->insert(['rule_id' => $rule->id, 'channel_id' => $rule->channel_id, 'event_name' => 'x', 'status' => $status, 'error_message' => $error, 'created_at' => $at]);
        }
        $this->assertSame(['fails', '2026-12-25 10:00:00', '2026-12-25 12:00:00', null], array_slice(array_values($this->state()), 0, 4));

        // The next failure keeps what the log knew.
        $this->receiver(new Response(500));
        $this->assertSame(['fails', '2026-12-25 10:00:00'], array_slice(array_values($this->test($rule->channel_id)['channel']), 0, 2));
    }

    public function testTheLogOfAnEarlierChannelOrAddressIsNotIts(): void
    {
        $rule = $this->rule(Conditions::STOPPED_CALLED);
        DB::table('alert_log')->insert(['rule_id' => $rule->id, 'channel_id' => $rule->channel_id, 'event_name' => 'x', 'status' => 'sent', 'created_at' => '2026-12-25 10:00:00']);
        DB::table('alert_channels')->update(['created_at' => '2026-12-25 11:00:00']);
        $this->receiver(new Response(500));
        $this->assertSame(['fails', null], array_slice(array_values($this->test($rule->channel_id)['channel']), 0, 2));

        DB::table('alert_channels')->update(['last_ok' => null, 'last_failed_at' => null, 'failing_since' => null, 'created_at' => '2026-12-25 09:00:00']);
        $this->receiver(new Response(500));
        $this->assertSame(['fails', null], array_slice(array_values($this->test($rule->channel_id)['channel']), 0, 2), 'sent to the address before');
    }

    public function testTheMailServerIsNamed(): void
    {
        $mail = new class extends Mail {
            protected static function service(array $config): ?Service
            {
                return new class extends Service {
                    public function __construct()
                    {
                    }

                    public function __get($key)
                    {
                        return ['id' => 5, 'name' => 'company_mail', 'label' => 'Company mail', 'type' => 'smtp_email',
                            'config' => ['host' => 'mail.example.org', 'port' => '587', 'username' => 'server@example.org', 'password' => 'marker']][$key] ?? null;
                    }
                };
            }

            protected static function mailer(int $id)
            {
                throw new \Exception('Connection could not be established with host "mail.example.org:587"');
            }
        };
        $this->assertSame(['service_id' => 5, 'service' => 'company_mail', 'label' => 'Company mail', 'type' => 'smtp_email', 'host' => 'mail.example.org', 'port' => 587], $mail::route());
        $this->expectExceptionMessage('The mail server mail.example.org, port 587 (email service "company_mail"), could not be reached.');
        $mail::send(['recipients' => ['a@example.org']], 'T', 'x');
    }

    public function testWhatIsRecordedOfAChannelAndARule(): void
    {
        $channel = $this->channel('email', ['recipients' => ['a@example.org', 'b@example.org'], 'timezone' => 'Europe/Berlin']);
        $this->assertSame(['name' => 'Ops', 'type' => 'email', 'is_active' => true, 'recipients' => 'a@example.org, b@example.org',
            'service_id' => null, 'from' => null, 'timezone' => 'Europe/Berlin', 'url' => 'https://93.184.216.34/hook', 'routing_key' => null], Changes::of($channel));
        $rule = $this->rule(Conditions::REFUSED, ['count' => 3, 'minutes' => 5]);
        $this->assertSame(['name' => 'key.refused_repeatedly', 'event_pattern' => 'key.refused_repeatedly', 'channel' => 'Ops', 'severity' => 'warning',
            'rate_limit_seconds' => 0, 'template_message' => null, 'is_active' => true, 'count' => 3, 'minutes' => 5], Changes::of($rule));
        $this->assertSame([], Changes::of(null));
    }

    // ---- server.problem

    private function server(?array $wrong = null, ?array $gone = null): void
    {
        ServerHealth::$read = fn () => ['checks' => [
            ['name' => 'cache', 'ok' => $wrong === null, 'detail' => $wrong[0] ?? 'Keeps and returns values.', 'consequence' => $wrong[1] ?? null, 'gone' => null],
            ['name' => 'disk', 'ok' => null, 'detail' => 'The free space is not known here.', 'consequence' => null, 'gone' => null],
            ['name' => 'scheduler', 'ok' => true, 'detail' => 'Last run less than a minute ago.', 'consequence' => null, 'gone' => $gone],
        ]];
    }

    public function testAProblemOfTheServerIsToldOnce(): void
    {
        $this->serverAddress('https://df.example.org');
        $this->rule(Conditions::SERVER);
        $this->server();
        $this->assertSame(0, Check::run());

        $this->server(['Does not keep values.', 'Every call looks up its key and role again and takes longer.']);
        for ($i = 0; $i < 90; $i++) {
            $this->later(60);
            Check::run();
        }
        $this->assertSame(["The server has a problem: Cache\n"
            . "Cache: Does not keep values. Every call looks up its key and role again and takes longer.\nhttps://df.example.org/dreamfactory/dist/#/system-settings/health"], $this->texts());

        $this->server();
        $this->later(4000);
        Check::run();
        $this->server(['Does not keep values.']);
        $this->later(60);
        $this->assertSame(1, Check::run(), 'and again when it comes back');
    }

    public function testOneAnswerThatDidNotComeIsNoNews(): void
    {
        $this->rule(Conditions::SERVER);
        $times = 0;
        ServerHealth::$read = function () use (&$times) {
            return ['checks' => [['name' => 'cache', 'ok' => $times++ > 0, 'detail' => 'x']]];
        };
        $this->assertSame(0, Check::run());
    }

    public function testATimeWithoutTheSchedulerIsToldWhenItIsOver(): void
    {
        $this->rule(Conditions::SERVER);
        Check::run();
        $this->later(3240);
        $this->server(null, ['from' => '2026-12-25 20:00:00', 'to' => '2026-12-25 20:54:00', 'minutes' => 54, 'detail' => 'Scheduled jobs did not run for 54 minutes. They run again.']);
        for ($i = 0; $i < 70; $i++) {
            Check::run();
            $this->later(60);
        }
        $this->assertSame(["The server had a problem: Scheduler\nScheduler: Scheduled jobs did not run for 54 minutes. They run again. Alerts that read the logs come late."], $this->texts());
    }

    public function testTheReadyRuleAndItsSettings(): void
    {
        $this->assertContains(Conditions::SERVER, array_column(Conditions::presets(), 'event_pattern'));
        $event = array_column(Conditions::events(), null, 'pattern')[Conditions::SERVER];
        $this->assertSame([], $event['settings']);
        $this->assertSame([], Conditions::checked(Conditions::SERVER, ['app_id' => 4]));
        $this->rule(Conditions::SERVER);
        $this->test(AlertRule::first()->channel_id);
        $this->assertStringContainsString('- the server has a problem with its database, cache, disk or scheduler', $this->texts()[0]);
    }

    // ---- api.failing

    private function roles(): void
    {
        Schema::create('role', fn ($t) => [$t->unsignedInteger('id'), $t->boolean('is_active')->default(true)]);
        Schema::create('role_service_access', fn ($t) => [$t->unsignedInteger('role_id'), $t->unsignedInteger('service_id')->nullable(), $t->integer('verb_mask')]);
        Schema::create('user', fn ($t) => [$t->unsignedInteger('id'), $t->boolean('is_active')->default(true)]);
        Schema::create('user_to_app_to_role', fn ($t) => [$t->unsignedInteger('user_id'), $t->unsignedInteger('role_id')]);
        Schema::table('app', function ($t) {
            $t->unsignedInteger('role_id')->nullable();
            $t->boolean('is_active')->default(true);
        });
        DB::table('role')->insert([['id' => 1], ['id' => 2], ['id' => 3]]);
        DB::table('role_service_access')->insert([['role_id' => 1, 'service_id' => 11, 'verb_mask' => 1], ['role_id' => 2, 'service_id' => null, 'verb_mask' => 1], ['role_id' => 3, 'service_id' => 11, 'verb_mask' => 0]]);
    }

    public function testAnApiNobodyCanCallIsNotTold(): void
    {
        $this->roles();
        $this->rule(Conditions::FAILING);
        $this->failedCall(30, ['service_name' => 'lending', 'console' => true], 5);
        Check::run();
        $this->assertSame([], $this->texts(), 'only the admin interface asked');

        DB::table('app')->where('id', 4)->update(['role_id' => 1]);
        $this->later(60);
        Check::run();
        $this->assertStringContainsString('Affected: the key "Claims dashboard".', $this->texts()[0], 'news as soon as somebody can call it');
    }

    public function testACallOfAnAdministratorIsToldWithoutAKey(): void
    {
        $this->roles();
        $this->rule(Conditions::FAILING);
        $this->failedCall(30, ['service_name' => 'lending', 'console' => false], 5);
        Check::run();
        $this->assertCount(1, $this->texts());
    }

    public function testWhatThePagesOfTheAdminInterfaceReadIsNoCallerOfAnApi(): void
    {
        $this->roles();
        Schema::table('agent_activity_ledger', fn ($t) => $t->boolean('not_interface')->nullable());
        $this->rule(Conditions::FAILING);
        $this->failedCall(30, ['service_name' => 'lending', 'app_id' => 1], 5);
        Check::run();
        $this->assertSame([], $this->texts());

        $this->later(60);
        $this->failedCall(5, ['service_name' => 'lending', 'app_id' => 1, 'not_interface' => true], 5);
        Check::run();
        $this->assertCount(1, $this->texts(), 'a program with the same key');
    }

    public function testWhoAFailingApiConcernsAndSinceWhen(): void
    {
        $this->roles();
        $this->rule(Conditions::FAILING, ['service_id' => 11]);
        $this->call(9000, ['service_name' => 'lending']);
        $this->failedCall(7230, ['service_name' => 'lending', 'table_name' => 'loans']);
        $this->failedCall(30, ['service_name' => 'lending', 'table_name' => 'loans'], 5);
        Check::run();
        $this->assertStringEndsWith('with status 500. Its calls have failed since 2026-12-25 18:00 UTC. No key can call it.', $this->texts()[0]);

        DB::table('app')->whereIn('id', [1, 4])->update(['role_id' => 1]);
        DB::table('app')->where('id', 5)->update(['role_id' => 2]);
        DB::table('app')->where('id', 9)->update(['role_id' => 3]);
        DB::table('user')->insert(['id' => 7]);
        DB::table('user_to_app_to_role')->insert([['user_id' => 7, 'role_id' => 1], ['user_id' => 7, 'role_id' => 2]]);
        $this->receiver();
        $this->later(7200);
        $this->failedCall(30, ['service_name' => 'lending', 'table_name' => 'loans'], 5);
        Check::run();
        $this->assertStringEndsWith(' Affected: 2 keys that can call it, "Claims dashboard", "Night batch". 1 user can call it signed in.', $this->texts()[0]);
    }
}
