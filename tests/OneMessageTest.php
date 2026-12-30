<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Handlers\AlertEventHandler;
use DreamFactory\Core\Alerts\Http\Controllers\AlertsController;
use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertLog;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use DreamFactory\Core\Alerts\Support\Check;
use DreamFactory\Core\Alerts\Support\Conditions;
use DreamFactory\Core\Alerts\Support\Links;
use DreamFactory\Core\Alerts\Support\State;
use DreamFactory\Core\Alerts\Support\Told;
use DreamFactory\Core\Events\ServiceModifiedEvent;
use DreamFactory\Core\Models\Service;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** One event makes one message for an address, however many rules and channels lead there. */
class OneMessageTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ChannelWebhook::$handler = null;
        parent::tearDown();
    }

    /** @return array<int, array{0: string, 1: ?string, 2: ?array}> status, sentence and with_rule_ids by rule */
    private function log(): array
    {
        return AlertLog::orderBy('id')->get()->mapWithKeys(fn ($row) => [$row->rule_id => [
            $row->status, $row->error_message, json_decode($row->payload_sent, true)['with_rule_ids'] ?? null,
        ]])->all();
    }

    private function named(AlertRule $rule, string $name, array $more = []): AlertRule
    {
        $rule->update(['name' => $name] + $more);

        return $rule;
    }

    private function eventRule(string $name, AlertChannel $channel, array $more = []): AlertRule
    {
        return AlertRule::create($more + ['name' => $name, 'event_pattern' => 'system.agent.*', 'channel_id' => $channel->id,
            'severity' => 'info', 'rate_limit_seconds' => 0, 'is_active' => true]);
    }

    // ---- conditions

    public function testTwoRulesForOneKeyAndOneAddress(): void
    {
        $one = $this->named($this->rule(Conditions::STOPPED_CALLED, ['app_id' => 4]), 'Portal');
        $all = $this->named($this->rule(Conditions::STOPPED_CALLED), 'All keys');
        $this->refusedCall(20, 'key_off');

        $this->assertSame(1, Check::run());
        $this->assertCount(1, $this->sent);
        $this->assertSame([
            $all->id => ['sent', null, null],
            $one->id => ['sent', 'In the message of the rule "All keys".', [$all->id]],
        ], $this->log());
        $payload = json_decode(AlertLog::where('rule_id', $one->id)->sole()->payload_sent, true);
        $this->assertStringStartsWith('The stopped key "Claims dashboard" is still used', $payload['text']);

        $this->later(60);
        $this->refusedCall(5, 'key_off');
        Check::run();
        $this->assertCount(1, $this->sent);
        $this->assertSame(2, AlertLog::count());
    }

    public function testWhatTheOtherRuleDidNotFindIsTold(): void
    {
        $one = $this->named($this->rule(Conditions::STOPPED_CALLED, ['app_id' => 4]), 'Portal', ['severity' => 'critical']);
        $all = $this->named($this->rule(Conditions::STOPPED_CALLED), 'All keys');
        $this->refusedCall(20, 'key_off');
        $this->refusedCall(20, 'key_off', ['app_id' => 5]);

        $this->assertSame(2, Check::run());
        $this->assertStringStartsWith('The stopped key "Claims dashboard" is', $this->texts()[0]);
        $this->assertStringStartsWith('The stopped key "Night batch" is', $this->texts()[1]);
        $this->assertStringNotContainsString('Claims dashboard', $this->texts()[1]);
        $this->assertSame([
            $one->id => ['sent', null, null],
            $all->id => ['sent', 'Partly in the message of the rule "Portal".', [$one->id]],
        ], $this->log());
    }

    public function testAnotherAddressGetsItsOwnMessage(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->rule(Conditions::STOPPED_CALLED)->update(
            ['channel_id' => $this->channel('webhook', ['url' => 'https://93.184.216.34/other'])->id]
        );
        $this->refusedCall(20, 'key_off');

        $this->assertSame(2, Check::run());
        $this->assertCount(2, $this->sent);
    }

    public function testARuleMadeLaterDoesNotRepeatWhatWasTold(): void
    {
        $all = $this->named($this->rule(Conditions::STOPPED_CALLED), 'All keys');
        $this->refusedCall(20, 'key_off');
        Check::run();
        $one = $this->rule(Conditions::STOPPED_CALLED, ['app_id' => 4], 0);
        $this->later(600);
        $this->refusedCall(20, 'key_off');

        $this->assertSame(0, Check::run());
        $this->assertCount(1, $this->sent);
        $this->assertSame(['sent', 'In the message of the rule "All keys".', [$all->id]], $this->log()[$one->id]);

        // both tell it again after an hour of quiet, together
        $this->later(3700);
        $this->refusedCall(20, 'key_off');
        $this->assertSame(1, Check::run());
        $this->assertCount(2, $this->sent);
    }

    public function testWhatARemovedRuleToldDoesNotCount(): void
    {
        $first = $this->rule(Conditions::STOPPED_CALLED);
        $this->refusedCall(20, 'key_off');
        Check::run();
        (new AlertsController())->deleteRule($first->id);
        $this->rule(Conditions::STOPPED_CALLED, [], 0);
        $this->later(60);
        $this->refusedCall(20, 'key_off');

        $this->assertSame(1, Check::run());
        $this->assertCount(2, $this->sent);
    }

    public function testAMoreSevereRuleStillSpeaks(): void
    {
        $this->rule(Conditions::REFUSED, ['count' => 2]);
        $this->rule(Conditions::REFUSED, ['count' => 9])->update(['severity' => 'critical']);
        $this->rule(Conditions::REFUSED, ['count' => 6]);
        $this->refusedCall(20, 'not_allowed', [], 3);
        Check::run();
        $this->assertCount(1, $this->sent);

        $this->later(60);
        $this->refusedCall(20, 'not_allowed', [], 4);
        Check::run();
        $this->assertCount(1, $this->sent, 'seven calls: nothing new for the same severity');

        $this->refusedCall(1, 'not_allowed', [], 9);
        $this->later(60);
        Check::run();
        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString('16 calls refused', $this->texts()[1]);
    }

    public function testEachChangeOfAKeyIsToldOnce(): void
    {
        $this->rule(Conditions::CHANGED);
        $this->rule(Conditions::CHANGED, ['app_id' => 4]);
        foreach ([false, true, false] as $i => $on) {
            $this->change(5, [['field' => 'is_active', 'old' => !$on, 'new' => $on]]);
            $this->assertSame(1, Check::run());
            $this->assertCount($i + 1, $this->sent);
            $this->later(60);
        }
    }

    public function testARefusedMessageIsTriedOnceAndRepeatedOnce(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->rule(Conditions::STOPPED_CALLED, ['app_id' => 4]);
        $this->receiver(new Response(503), new Response(200));
        $this->refusedCall(20, 'key_off');

        $this->assertSame(0, Check::run());
        $this->assertCount(1, $this->sent);
        $this->assertSame(['failed', 'failed'], AlertLog::orderBy('id')->pluck('status')->all());
        $this->assertSame([false, false], AlertChannel::orderBy('id')->pluck('last_ok')->all());

        $this->later(60);
        $this->assertSame(1, Check::run());
        $this->assertCount(2, $this->sent);
        $this->later(60);
        $this->assertSame(0, Check::run());
        $this->assertSame(['failed', 'failed', 'sent', 'sent'], AlertLog::orderBy('id')->pluck('status')->all());
    }

    public function testWhatWasToldIsForgottenInTheEnd(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->refusedCall(20, 'key_off');
        Check::run();
        $told = fn () => DB::table(State::TABLE)->where('subject', 'like', 'told:%')->count();
        $this->assertSame(1, $told());
        $this->later(3 * 86400);
        Check::run();
        $this->assertSame(0, $told());
        $this->assertNotNull(State::checkedAt());
    }

    // ---- events

    public function testEventThatMatchesSeveralRules(): void
    {
        $first = $this->eventRule('Agents', $this->channel('slack'));
        $second = $this->eventRule('Everything', $this->channel('slack'), ['event_pattern' => 'system.*', 'severity' => 'critical']);
        $third = $this->eventRule('Elsewhere', $this->channel('slack', ['url' => 'https://93.184.216.34/other']));

        AlertEventHandler::fire('system.agent.created', 'Agent created');
        $this->assertCount(2, $this->sent);
        $this->assertSame([
            $second->id => ['sent', null, null],
            $first->id  => ['sent', 'In the message of the rule "Everything".', [$second->id]],
            $third->id  => ['sent', null, null],
        ], $this->log());

        AlertEventHandler::fire('system.agent.created', 'Agent created');
        $this->assertCount(4, $this->sent, 'the next event is told again');
    }

    public function testRuleThatIsHeldBackOrOffLeavesTheMessageToTheOther(): void
    {
        $channel = $this->channel();
        $off = AlertChannel::create(['name' => 'Off', 'type' => 'webhook', 'is_active' => false, 'config' => $channel->config]);
        $this->eventRule('Off', $off, ['severity' => 'critical']);
        $held = $this->eventRule('Held', $channel, ['severity' => 'warning', 'rate_limit_seconds' => 600]);
        AlertLog::create(['rule_id' => $held->id, 'event_name' => 'system.agent.created', 'status' => 'sent']);
        $this->eventRule('Agents', $channel);

        AlertEventHandler::fire('system.agent.created', 'Agent created');
        $this->assertSame(['skipped', 'throttled', 'sent'], AlertLog::orderBy('id')->skip(1)->take(9)->pluck('status')->all());
        $this->assertCount(1, $this->sent);
    }

    // ---- addresses

    public function testRecipientsAreAddressesOfTheirOwn(): void
    {
        $told = new Told();
        $finding = [['subject' => 'app:4', 'fired' => 1000, 'seen' => 1000]];
        $told->note(array_keys(Told::addresses('email', ['recipients' => ['A@example.org']])), 'x', $finding, 7, 1);

        [$left, $by] = $told->untold(array_keys(Told::addresses('email', ['recipients' => ['a@example.org', 'b@example.org']])), 'x', $finding, 1);
        $this->assertSame([[], $finding], array_values($left));
        $this->assertSame([7], $by);
        [$left] = $told->untold(['mail:a@example.org'], 'y', $finding, 1);
        $this->assertSame([$finding], array_values($left), 'another event');
    }

    #[DataProvider('pairs')]
    public function testSameAddress(bool $same, array $one, array $other): void
    {
        $this->assertSame($same, array_keys(Told::addresses(...$one)) === array_keys(Told::addresses(...$other)));
    }

    public static function pairs(): array
    {
        $url = ['url' => 'https://example.org/hook'];
        $key = str_repeat('a', 32);

        return [
            'slack and webhook'   => [true, ['slack', $url], ['webhook', ['url' => ' https://example.org/hook ']]],
            'another path'        => [false, ['slack', $url], ['slack', ['url' => 'https://example.org/Hook']]],
            'another format'      => [false, ['teams', $url], ['webhook', $url]],
            'pagerduty'           => [true, ['pagerduty', ['routing_key' => $key]], ['pagerduty', ['routing_key' => $key] + $url]],
            'pagerduty, two keys' => [false, ['pagerduty', ['routing_key' => $key]], ['pagerduty', ['routing_key' => strrev("b$key")]]],
        ];
    }

    /** The services of the application: an email service that keeps what it sends, and the group of each type. */
    private function services(): object
    {
        if (!class_exists('ServiceManager', false)) {
            class_alias(\DreamFactory\Core\Facades\ServiceManager::class, 'ServiceManager');
        }
        DB::connection()->getSchemaBuilder()->table('service', function ($t) {
            $t->boolean('is_active')->default(true);
            $t->text('config')->nullable();
        });
        $services = new class {
            public array $mails = [];

            public ?string $refuses = null;

            public function getServiceType($type): object
            {
                return new class($type) {
                    public function __construct(private readonly string $type)
                    {
                    }

                    public function getGroup(): string
                    {
                        return ['mysql' => 'Database', 'nodejs' => 'Script', 'smtp_email' => 'Email', 'saml' => 'SSO'][$this->type] ?? 'MCP';
                    }

                    public function getConfigHandler(): ?string
                    {
                        return null;
                    }
                };
            }

            public function getServiceById($id): self
            {
                return $this;
            }

            public function sendEmail($data): void
            {
                if (in_array($this->refuses, $data['to'], true)) {
                    throw new \Exception('refused', 550);
                }
                $this->mails[] = [$data['to'], $data['alert_text']];
            }
        };
        $this->app->instance('df.service', $services);

        return $services;
    }

    private function mailRule(string $event, array $recipients, array $conditions = []): AlertRule
    {
        $channel = AlertChannel::create(['name' => 'Mail', 'type' => 'email', 'is_active' => true,
            'config' => ['recipients' => $recipients, 'from' => 'server@example.org']]);
        $rule = $this->rule($event, $conditions);
        $rule->update(['channel_id' => $channel->id]);

        return $rule;
    }

    private function mailServices(): object
    {
        $this->serverAddress('https://api.example.org');
        $services = $this->services();
        DB::table('service')->insert(['id' => 20, 'name' => 'mail', 'type' => 'smtp_email',
            'config' => json_encode(['host' => 'mail.example.org', 'port' => 25])]);

        return $services;
    }

    public function testEachRecipientGetsOneMail(): void
    {
        $services = $this->mailServices();
        $first = $this->mailRule(Conditions::STOPPED_CALLED, ['a@example.org']);
        $second = $this->mailRule(Conditions::STOPPED_CALLED, ['A@example.org', 'b@example.org', 'c@example.org']);
        $this->refusedCall(20, 'key_off');

        $this->assertSame(2, Check::run());
        $this->assertSame([['a@example.org'], ['b@example.org', 'c@example.org']], array_column($services->mails, 0));
        $this->assertSame([
            $first->id  => ['sent', null, null],
            $second->id => ['sent', 'Partly in the message of the rule "key.stopped_called".', [$first->id]],
        ], $this->log());
    }

    public function testRecipientsWhoMissDifferentThingsGetWhatTheyMiss(): void
    {
        $services = $this->mailServices();
        $this->mailRule(Conditions::STOPPED_CALLED, ['a@example.org'], ['app_id' => 4])->update(['severity' => 'critical']);
        $all = $this->mailRule(Conditions::STOPPED_CALLED, ['a@example.org', 'b@example.org']);
        $this->refusedCall(20, 'key_off');
        $this->refusedCall(20, 'key_off', ['app_id' => 5]);
        Check::run();

        $this->assertSame([['a@example.org'], ['a@example.org'], ['b@example.org']], array_column($services->mails, 0));
        $has = fn (int $mail) => [str_contains($services->mails[$mail][1], 'Claims dashboard'), str_contains($services->mails[$mail][1], 'Night batch')];
        $this->assertSame([[true, false], [false, true], [true, true]], array_map($has, [0, 1, 2]));
        $links = fn (int $mail) => array_map(fn (int $id) => str_contains($services->mails[$mail][1], "/api-keys/$id"), [4, 5]);
        $this->assertSame([[true, false], [false, true], [true, true]], array_map($links, [0, 1, 2]));
        $this->assertStringContainsString('2 keys that were stopped', json_decode(AlertLog::where('rule_id', $all->id)->sole()->payload_sent, true)['text']);
    }

    public function testARecipientTheMailServerRefusesIsNotTriedAgain(): void
    {
        $services = $this->mailServices();
        $services->refuses = 'gone@example.org';
        $first = $this->mailRule(Conditions::STOPPED_CALLED, ['a@example.org', 'gone@example.org']);
        $second = $this->mailRule(Conditions::STOPPED_CALLED, ['a@example.org', 'gone@example.org'], ['app_id' => 4]);
        $this->refusedCall(20, 'key_off');
        Check::run();
        $this->later(60);
        Check::run();

        $this->assertCount(1, $services->mails);
        $this->assertSame([
            $first->id  => ['sent', 'Sent, but the mail server did not accept gone@example.org.', null],
            $second->id => ['sent', 'In the message of the rule "key.stopped_called".', [$first->id]],
        ], $this->log());
    }

    // ---- links and addresses of callers

    public function testLinkToTheKeyWhenTheServerAddressIsKnown(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->serverAddress('https://api.example.org');
        $this->refusedCall(20, 'key_off', ['client_ip' => '203.0.113.7']);
        Check::run();

        $this->assertSame("The stopped key \"Claims dashboard\" is still used\n"
            . '"Claims dashboard" (stopped): 1 call refused, the last GET claims/members at 2026-12-25 20:00 UTC from the address 203.0.113.7.' . "\n"
            . 'https://api.example.org/dreamfactory/dist/#/api-connections/api-keys/4', $this->texts()[0]);
    }

    public function testLinksOfSeveralKeys(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->serverAddress('https://api.example.org:8443');
        $this->refusedCall(20, 'key_off');
        $this->refusedCall(20, 'old_key', ['app_id' => 77, 'caller' => 'Old portal', 'client_ip' => '2001:db8::1']);
        $this->refusedCall(20, 'key_off', ['app_id' => 9, 'caller' => 'Loan agent']);
        Check::run();

        $base = 'https://api.example.org:8443/dreamfactory/dist/#';
        $lines = explode("\n", $this->texts()[0]);
        $this->assertCount(7, $lines);
        $this->assertStringContainsString('from the address 2001:db8::1.', $this->texts()[0]);
        foreach (['/api-connections/api-keys/4', '/activity?key=77', '/agents'] as $page) {
            $this->assertContains($base . $page, $lines);
        }
    }

    public function testOneLinkForSeveralChangesOfAKey(): void
    {
        $this->rule(Conditions::CHANGED);
        $this->serverAddress('https://api.example.org');
        $this->change(9, [['field' => 'is_active', 'old' => true, 'new' => false]]);
        $this->change(5, [['field' => 'is_active', 'old' => false, 'new' => true]]);
        Check::run();

        $lines = explode("\n", $this->texts()[0]);
        $this->assertCount(4, $lines);
        $this->assertSame('The key "Claims dashboard" was changed', $lines[0]);
        $this->assertStringEndsWith('/api-connections/api-keys/4', $lines[3]);
    }

    public function testLinkToAnApi(): void
    {
        $this->rule(Conditions::FAILING);
        $this->serverAddress('https://api.example.org');
        $this->failedCall(20, [], 5);
        Check::run();

        // Types come from the application; without them the link leads to the calls.
        $this->assertStringEndsWith('https://api.example.org/dreamfactory/dist/#/activity?api=Claims', $this->texts()[0]);
    }

    public function testLinkToThePageOfAnApi(): void
    {
        $this->serverAddress('https://api.example.org');
        $this->services();
        foreach (['mysql' => '/api-connections/api-types/database/10', 'nodejs' => '/api-connections/api-types/scripting/10',
                  'smtp_email' => '/api-connections/api-types/utility/10', 'saml' => '/api-security/authentication/10',
                  'other' => '/activity?api=Claims'] as $type => $page) {
            DB::table('service')->where('id', 10)->update(['type' => $type]);
            $this->assertSame([10 => 'https://api.example.org/dreamfactory/dist/#' . $page], Links::make()->apis([10, 99]));
        }
    }

    public function testMessageAboutAChangedApiHasALink(): void
    {
        $this->serverAddress('https://api.example.org');
        $this->services();
        $this->eventRule('APIs', $this->channel(), ['event_pattern' => 'system.service.*']);
        $api = (new Service())->forceFill(['id' => 10, 'name' => 'claims', 'type' => 'mysql']);
        (new AlertEventHandler())->onServiceModified(new ServiceModifiedEvent($api));

        $this->assertStringEndsWith("_\nhttps://api.example.org/dreamfactory/dist/#/api-connections/api-types/database/10", $this->texts()[0]);
        DB::table('system_custom')->delete();
        (new AlertEventHandler())->onServiceModified(new ServiceModifiedEvent($api));
        $this->assertStringEndsWith(' UTC_', $this->texts()[1]);
    }

    #[DataProvider('noAddresses')]
    public function testNoLinkWithoutAnAddressOthersCanOpen(mixed $origin): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->serverAddress($origin);
        $this->refusedCall(20, 'key_off');
        Check::run();

        $this->assertStringNotContainsString('dreamfactory/dist', $this->texts()[0]);
    }

    public static function noAddresses(): array
    {
        return array_map(fn ($o) => [$o], ['', null, ['x'], 'api.example.org', 'http://localhost:8080', 'http://127.0.0.1',
            'http://[::1]', 'ftp://example.org', 'https://me:pw@example.org', "https://example.org\nhello", 'https://exa<mple.org']);
    }

    public function testVariablesOfATemplate(): void
    {
        $this->rule(Conditions::STOPPED_CALLED)->update(['template' => ['message' => '{{entity}} {{address}} {{link}}']]);
        $this->serverAddress('https://api.example.org/');
        $this->refusedCall(20, 'key_off', ['client_ip' => '203.0.113.7']);
        Check::run();

        $this->assertSame(['Claims dashboard 203.0.113.7 https://api.example.org/dreamfactory/dist/#/api-connections/api-keys/4'], $this->texts());
    }

    public function testALogWithoutAddressesIsRead(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        DB::connection()->getSchemaBuilder()->table('agent_activity_ledger', fn ($t) => $t->dropColumn('client_ip'));
        $this->refusedCall(20, 'key_off');

        $this->assertSame(1, Check::run());
        $this->assertStringEndsWith('20:00 UTC.', $this->texts()[0]);
    }

    // ---- the test of a channel

    private function test(AlertChannel $channel): string
    {
        $this->receiver();
        (new AlertsController())->testChannel(Request::create('/', 'POST'), $channel->id);

        return $this->texts()[0];
    }

    public function testTheTestSaysWhatTheChannelTells(): void
    {
        $channel = $this->channel();
        $this->assertSame("Test: DreamFactory alerts arrive here\n"
            . "This is a test of the channel \"Ops\". Alerts arrive here.\nNo alert is set up for it yet.\n"
            . "Messages have no links yet, because the address of this server is not known. Enter it in the admin interface: Alerts, Address of this server.\n"
            . 'Sent 2026-12-25 20:00 UTC.', $this->test($channel));

        DB::table('app_old_key')->insert(['digest' => str_repeat('0', 64), 'app_id' => 77, 'name' => 'Old portal']);
        foreach ([
            [Conditions::STOPPED_CALLED, ['app_id' => 77]], [Conditions::REFUSED, []], [Conditions::REFUSED, ['count' => 1, 'minutes' => 1, 'app_id' => 4]],
            [Conditions::FAILING, ['service_id' => 10]], [Conditions::CHANGED, []], [Conditions::CHANGED, []],
            ['system.role.*', []], ['system.user.created', []], ['system.agent.access_*', []], ['my.event', []],
        ] as [$event, $conditions]) {
            $this->rule($event, $conditions)->update(['channel_id' => $channel->id]);
        }
        $this->rule('system.service.*')->update(['channel_id' => $channel->id, 'is_active' => false]);
        $this->rule('system.service.*');
        $this->serverAddress('https://api.example.org');

        $this->assertSame([
            'Test: DreamFactory alerts arrive here',
            'This is a test of the channel "Ops". Alerts arrive here.',
            'It tells you when',
            '- the key "Old portal" is used after it was stopped, replaced or deleted',
            '- a key is refused 5 times within 10 minutes',
            '- the key "Claims dashboard" is refused once within a minute',
            '- the API "Claims" fails 5 times within 10 minutes and answers no call',
            '- a key is stopped, started, replaced or deleted',
            '- a role is created, changed or deleted',
            '- a user is created',
            '- an AI agent asks for access, gets the access it asked for or is denied the access it asked for',
            '- the event my.event happens',
            'Change this: https://api.example.org/dreamfactory/dist/#/alerts',
            'Sent 2026-12-25 20:00 UTC.',
        ], explode("\n", $this->test($channel)));
    }

    public function testTheTestSaysWhenNothingElseIsSent(): void
    {
        $channel = $this->channel();
        $channel->update(['is_active' => false]);
        $this->assertStringContainsString('The channel is switched off', $this->test($channel));
        $this->app['config']->set('alerts.enabled', false);
        $this->assertStringContainsString('Alerts are switched off on this server', $this->test($channel));
    }
}
