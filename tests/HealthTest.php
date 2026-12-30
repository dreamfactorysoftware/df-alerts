<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use DreamFactory\Core\Alerts\Support\Check;
use DreamFactory\Core\Alerts\Support\Conditions;
use DreamFactory\Core\Alerts\Support\Health;
use DreamFactory\Core\Alerts\Support\State;
use DreamFactory\Core\Alerts\Support\TestMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** APIs that are asked whether they answer, for the rules on failing APIs. */
class HealthTest extends TestCase
{
    use LogFixtures;

    /** @var string[] "service resource" of each question */
    private array $asked = [];

    /** @var array<string, string> what went wrong, by service */
    private array $broken = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness([], [], true);
        Carbon::setTestNow(Carbon::parse('2026-12-25 20:00:30', 'UTC'));
        $this->createLogs();
        $this->createKeysAndApis();
        Schema::table('service', function ($t) {
            $t->string('type')->default('db');
            $t->boolean('is_active')->default(true);
        });
        DB::table('service')->insert(['id' => 12, 'name' => 'rates', 'type' => 'remote']);
        DB::table('service')->insert(['id' => 13, 'name' => 'score', 'type' => 'script']);
        $this->receiver();
        if (!class_exists('ServiceManager', false)) {
            class_alias(\DreamFactory\Core\Facades\ServiceManager::class, 'ServiceManager');
        }
        $this->app->instance('df.service', new class () {
            public function getServiceType($type): object
            {
                return new class ($type) {
                    public function __construct(private string $type)
                    {
                    }

                    public function getGroup(): string
                    {
                        return ['db' => 'Database', 'remote' => 'Remote Service', 'script' => 'Script'][$this->type];
                    }
                };
            }
        });
        Health::$ask = function (object $api, string $resource): ?string {
            $this->asked[] = trim("$api->name $resource");

            return $this->broken[$api->name] ?? null;
        };
        foreach (['claims', 'lending', 'rates', 'score'] as $name) {
            $this->call(3600, ['service_name' => $name]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ChannelWebhook::$handler = null;
        Health::$ask = null;
        parent::tearDown();
    }

    /** What the minute job does, so many times. */
    private function minutes(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            Check::run();
            Health::run();
            $this->later(60);
        }
    }

    public function testEachApiIsAskedEveryFiveMinutesAndScriptsNever(): void
    {
        $this->rule(Conditions::FAILING);
        $this->minutes(5);
        sort($this->asked);
        $this->assertSame(['Claims _table', 'lending _table', 'rates'], $this->asked);

        $this->minutes(1);
        $this->assertCount(6, $this->asked);
        $this->assertSame([], $this->texts());
    }

    public function testAnApiThatDoesNotAnswerTwiceIsToldOnce(): void
    {
        $this->rule(Conditions::FAILING);
        $this->broken = ['rates' => 'Could not resolve host: rates.example.org'];
        $this->minutes(5);
        $this->assertSame([], $this->texts(), 'once is no news');

        $this->minutes(20);
        $this->assertSame(["The API \"rates\" is failing\n"
            . 'rates does not answer DreamFactory: its host was not found. Asked every 5 minutes, no answer since 2026-12-25 20:00 UTC.'], $this->texts());
    }

    public function testToldAgainWhenItComesBackAfterAnHour(): void
    {
        $this->rule(Conditions::FAILING);
        $this->broken = ['rates' => 'x'];
        $this->minutes(10);
        $this->broken = [];
        $this->minutes(70);
        $this->assertCount(1, $this->texts());

        $this->broken = ['rates' => 'x'];
        $this->minutes(12);
        $this->assertCount(2, $this->texts());
    }

    public function testWhatFailsWhenARuleStartsIsNamedAndNotTold(): void
    {
        $this->failedCall(1800, ['service_name' => 'lending'], 2);
        $request = fn (array $body) => \Illuminate\Http\Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
        $api = new \DreamFactory\Core\Alerts\Http\Controllers\AlertsController();
        $channel = $this->channel();
        $read = fn ($response) => json_decode($response->getContent(), true)['failing_now'] ?? null;

        $this->assertSame(['lending'], array_column($read($api->presets($request([]))), 'service'), 'before they are turned on');
        $made = $read($api->storePresets($request(['channel_id' => $channel->id])));
        $this->assertSame([['lending', '2026-12-25 19:30:30', '2026-12-25 19:30:30', null, null]], array_map(
            fn (array $a) => [$a['service'], $a['since'], $a['last_at'], $a['why'], $a['can_be_called']],
            $made
        ));
        $this->assertSame([], $read($api->storePresets($request(['channel_id' => $channel->id]))) ?? [], 'nothing new');
        $rule = (int) \DreamFactory\Core\Alerts\Models\AlertRule::where('event_pattern', Conditions::FAILING)->value('id');
        $listed = $read($api->rules());
        $this->assertSame([['lending', [$rule], [$rule]]], array_map(fn (array $a) => [$a['service'], $a['rule_ids'], $a['known_for']], $listed));

        $this->broken = ['lending' => 'Connection refused'];
        for ($hour = 0; $hour < 3; $hour++) {
            $this->failedCall(1, ['service_name' => 'lending'], 5);
            $this->minutes(70);
        }
        $this->assertSame([], $this->texts(), 'known, however long it goes on');

        $this->broken = [];
        $this->minutes(10);
        $this->broken = ['lending' => 'Connection refused'];
        $this->minutes(12);
        $this->assertCount(1, $this->texts(), 'it had answered in between');
    }

    public function testARuleThatIsTurnedOnAgainStartsAnew(): void
    {
        $rule = $this->rule(Conditions::FAILING);
        $rule->update(['is_active' => false]);
        $this->failedCall(60, ['service_name' => 'lending'], 5);
        $put = fn (array $body) => json_decode((new \DreamFactory\Core\Alerts\Http\Controllers\AlertsController())->updateRule(
            \Illuminate\Http\Request::create('/', 'PUT', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body)),
            $rule->id
        )->getContent(), true);
        $this->assertSame(['lending'], array_column($put(['is_active' => true])['failing_now'], 'service'));
        $this->assertArrayNotHasKey('failing_now', $put(['is_active' => true]));
        Check::run();
        $this->assertSame([], $this->texts());

        $this->call(-30, ['service_name' => 'lending']);
        $this->later(1200);
        $this->failedCall(5, ['service_name' => 'lending'], 5);
        Check::run();
        $this->assertCount(1, $this->texts());
    }

    public function testFailedCallsAndNoAnswerAreOneMessage(): void
    {
        $this->rule(Conditions::FAILING);
        $this->broken = ['lending' => 'SQLSTATE[HY000] [2002] Connection refused'];
        $this->minutes(4);
        $this->failedCall(10, ['service_name' => 'lending'], 5);
        $this->minutes(10);

        $this->assertCount(1, $this->texts());
        $this->assertStringContainsString('5 calls failed', $this->texts()[0]);
    }

    public function testAProcessThatWasEndedCountsAsNoAnswer(): void
    {
        $this->rule(Conditions::FAILING, ['service_id' => 12]);
        for ($i = 0; $i < 2; $i++) {
            // How the process that asked leaves it when its time is up.
            State::claimAsking(Carbon::now()->getTimestamp(), 30);
            State::saveApi(12, ['busy_until' => State::text(Carbon::now()->getTimestamp() + 20)]);
            $this->later(60);
            Health::run();
            $this->later(240);
        }
        Check::run();

        $this->assertStringContainsString('there was no answer in time', $this->texts()[0]);
    }

    public function testOneProcessAtATime(): void
    {
        $this->rule(Conditions::FAILING);
        $this->assertTrue(State::claimAsking(Carbon::now()->getTimestamp(), 30));
        $this->assertSame(0, Health::run());
        $this->later(60);
        $this->assertSame(3, Health::run());
    }

    public function testOnlyWhatARuleWantsToKnow(): void
    {
        $this->assertSame(0, Health::run(), 'no rule');

        $this->rule(Conditions::FAILING, ['service_id' => 11]);
        DB::table('service')->where('id', 11)->update(['is_active' => false]);
        $this->assertSame(0, Health::run(), 'the API is off');
        DB::table('service')->where('id', 11)->update(['is_active' => true]);
        AlertChannel::query()->update(['is_active' => false]);
        $this->assertSame(0, Health::run(), 'the channel is off');
        AlertChannel::query()->update(['is_active' => true]);
        $this->assertSame(1, Health::run());
        $this->assertSame(['lending _table'], $this->asked);
    }

    public function testApisThatNobodyCalledForAWeekAreLeftAlone(): void
    {
        $this->rule(Conditions::FAILING);
        DB::table('agent_activity_ledger')->where('service_name', '<>', 'rates')
            ->update(['occurred_at' => '2026-12-01 10:00:00']);
        DB::table('agent_activity_ledger')->where('service_name', 'rates')->delete();
        $this->assertSame(0, Health::run());
        $this->call(60, ['service_name' => 'rates', 'console' => true]);
        $this->assertSame(1, Health::run());
    }

    public function testASettingTurnsItOff(): void
    {
        $asks = fn () => array_column(Conditions::events(), 'asks_every', 'pattern');
        $this->assertSame([Conditions::FAILING => 5], $asks());

        $this->app['config']->set('alerts.check_apis', false);
        $this->rule(Conditions::FAILING);
        $this->assertSame(0, Health::run());
        $this->assertSame([], $asks());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('messages')]
    public function testTheMessageSaysTheKindOfProblemWithoutNames(string $error, string $says): void
    {
        $this->rule(Conditions::FAILING, ['service_id' => 11]);
        $this->broken = ['lending' => $error];
        $this->minutes(8);

        $this->assertStringContainsString("does not answer DreamFactory: $says. Asked", $this->texts()[0]);
        $this->assertStringNotContainsString('db.internal', $this->texts()[0]);
    }

    public function testTheTestOfAChannelSaysSoWhereItIsTrue(): void
    {
        $says = fn (int $id) => TestMessage::for(AlertChannel::find($this->rule(Conditions::FAILING, ['service_id' => $id])->channel_id))->plain;
        $this->assertStringContainsString('or does not answer when DreamFactory asks it', $says(12));
        $this->assertStringNotContainsString('DreamFactory asks', $says(13), 'a script is not asked');
    }

    public static function messages(): array
    {
        return [
            ["SQLSTATE[HY000] [1045] Access denied for user 'app'@'db.internal'", 'the login was not accepted'],
            ['connection to server at "db.internal", port 5432 failed: FATAL: password authentication failed for user "app"', 'the login was not accepted'],
            ['php_network_getaddresses: getaddrinfo for db.internal failed: Name or service not known', 'its host was not found'],
            ['connection to server at "db.internal", port 5432 failed: Connection refused', 'it could not be reached'],
            ['SSL certificate problem: self-signed certificate', 'no secure connection could be made'],
            ['Operation timed out after 5000 milliseconds', 'there was no answer in time'],
            ["SQLSTATE[HY000] [1049] Unknown database 'db.internal'", 'the database was not found'],
            ['', 'it answered with an error'],
        ];
    }
}
