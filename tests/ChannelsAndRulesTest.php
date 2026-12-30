<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Handlers\AlertEventHandler;
use DreamFactory\Core\Alerts\Http\Controllers\AlertsController;
use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use DreamFactory\Core\Alerts\Support\Conditions;
use DreamFactory\Core\Alerts\Support\Defaults;
use DreamFactory\Core\Alerts\Support\Mail;
use DreamFactory\Core\Alerts\Support\State;
use DreamFactory\Core\Models\Service;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The API behind the Alerts screen: channels of each type, conditions and the ready rules. */
class ChannelsAndRulesTest extends TestCase
{
    use LogFixtures;

    private AlertsController $api;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness([], [], true);
        $this->createLogs();
        $this->createKeysAndApis();
        $this->receiver();
        $this->api = new AlertsController();
    }

    protected function tearDown(): void
    {
        ChannelWebhook::$handler = null;
        parent::tearDown();
    }

    private function send(string $action, array $body, ...$id): array
    {
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
        $response = $this->api->$action($request, ...$id);

        return ['http' => $response->getStatusCode()] + json_decode($response->getContent(), true);
    }

    private function listed(string $what): array
    {
        return json_decode($this->api->$what()->getContent(), true);
    }

    // ---- channels

    public function testEmailChannel(): void
    {
        $id = $this->send('storeChannel', ['name' => 'On call', 'type' => 'email', 'recipients' => 'a@example.org, b@example.org; A@example.org'])['id'];
        $channel = $this->listed('channels')['resource'][0];

        $this->assertSame($id, $channel['id']);
        $this->assertSame(['A@example.org', 'b@example.org'], $channel['recipients']);
        $this->assertSame('A@example.org, b@example.org', $channel['target']);
        $this->assertSame([null, null, null], [$channel['last_test_at'], $channel['last_ok'], $channel['last_error']]);
    }

    public function testEmailChannelNeedsAddresses(): void
    {
        foreach ([null, '', [], 'nobody', ['a@example.org', "b@example.org\r\nBcc: c@example.org"], [['x']]] as $recipients) {
            $answer = $this->send('storeChannel', ['type' => 'email', 'recipients' => $recipients]);
            $this->assertSame(400, $answer['http'], json_encode($recipients));
        }
        $this->assertSame(0, AlertChannel::count());
    }

    public function testListSaysWhetherMailIsSetUp(): void
    {
        $mail = $this->listed('channels')['mail'];

        $this->assertSame([false, Mail::NOT_SET_UP], [$mail['ready'], $mail['reason']]);
    }

    public function testPagerDutyKeyIsCheckedAndNotShown(): void
    {
        $this->assertSame(400, $this->send('storeChannel', ['type' => 'pagerduty', 'routing_key' => 'short'])['http']);
        $key = str_repeat('c3', 16);
        $this->send('storeChannel', ['type' => 'pagerduty', 'routing_key' => $key]);

        $list = $this->api->channels()->getContent();
        $this->assertStringNotContainsString($key, $list);
        $channel = json_decode($list, true)['resource'][0];
        $this->assertSame([true, 'https://events.pagerduty.com/v2/enqueue'], [$channel['has_routing_key'], $channel['target']]);
    }

    public function testTestResultIsKept(): void
    {
        $channel = $this->channel('slack');
        $this->assertSame(['http' => 200, 'status' => 'sent', 'code' => 200], array_diff_key($this->send('testChannel', [], $channel->id), ['channel' => 1]));
        $row = $this->listed('channels')['resource'][0];
        $this->assertTrue($row['last_ok']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $row['last_test_at']);

        $this->receiver(new Response(404, [], 'no_service'));
        $error = 'The webhook is switched off or removed in Slack.';
        $this->assertSame(['http' => 200, 'status' => 'failed', 'code' => 404, 'message' => $error], array_diff_key($this->send('testChannel', [], $channel->id), ['channel' => 1]));
        $row = $this->listed('channels')['resource'][0];
        $this->assertSame([false, $error], [$row['last_ok'], $row['last_error']]);

        // The log has both.
        $log = $this->listed('log')['resource'];
        $this->assertSame([['failed', true, $error], ['sent', true, null]], array_map(fn (array $e) => [$e['status'], $e['is_test'], $e['error_message']], $log));
        $this->assertStringStartsWith('Test: DreamFactory alerts arrive here', json_decode($log[0]['payload_sent'], true)['text']);
    }

    public function testTheLogSaysWhyNothingWasSent(): void
    {
        $channel = $this->channel('slack');
        AlertRule::create(['name' => 'Agents', 'event_pattern' => 'system.agent.*', 'channel_id' => $channel->id,
            'severity' => 'info', 'rate_limit_seconds' => 0, 'is_active' => true]);
        $fire = fn () => AlertEventHandler::fire('system.agent.action', 'Something was done');
        $channel->update(['config' => ['url' => null]]);
        $fire();
        $channel->update(['config' => ['url' => 'https://93.184.216.34/hook'], 'is_active' => false]);
        $fire();
        $channel->update(['is_active' => true]);
        $fire();
        $this->assertSame([['sent', null], ['skipped', 'channel_off'], ['skipped', 'nobody']],
            array_map(fn (array $e) => [$e['status'], $e['skipped']], $this->listed('log')['resource']));
    }

    public function testChangingAChannel(): void
    {
        $channel = $this->channel('slack');
        $this->send('testChannel', [], $channel->id);

        $this->send('updateChannel', ['name' => 'Night shift', 'is_active' => false], $channel->id);
        $channel->refresh();
        $this->assertSame(['Night shift', false, true], [$channel->name, $channel->is_active, $channel->last_ok]);
        $this->assertSame('https://93.184.216.34/hook', $channel->config['url']);

        $this->assertSame(400, $this->send('updateChannel', ['url' => 'http://127.0.0.1/x'], $channel->id)['http']);
        $this->send('updateChannel', ['url' => 'https://93.184.216.34/other'], $channel->id);
        $channel->refresh();
        $this->assertSame('https://93.184.216.34/other', $channel->config['url']);
        $this->assertNull($channel->last_ok, 'the new address was not tried yet');

        $this->send('updateChannel', ['type' => 'email', 'recipients' => ['a@example.org']], $channel->id);
        $this->assertSame(['recipients' => ['a@example.org']], $channel->refresh()->config);
        $this->assertSame(404, $this->send('updateChannel', [], 999)['http']);
    }

    public function testRemovingAChannel(): void
    {
        $rule = $this->rule('system.role.*');
        $refused = $this->send('deleteChannel', [], $rule->channel_id);
        $this->assertSame(409, $refused['http']);
        $this->assertStringStartsWith('One rule sends to this channel.', $refused['error']['message']);

        $request = Request::create('/?with_rules=true', 'DELETE');
        $this->assertSame(200, $this->api->deleteChannel($request, $rule->channel_id)->getStatusCode());
        $this->assertSame([0, 0], [AlertChannel::count(), AlertRule::count()]);
    }

    public function testDefaultRecordsAreCreatedOnce(): void
    {
        Defaults::ensure();
        $this->assertSame([1, 3], [AlertChannel::count(), AlertRule::count()]);
        AlertRule::query()->delete();
        AlertChannel::query()->delete();
        Defaults::ensure();
        $this->assertSame([0, 0], [AlertChannel::count(), AlertRule::count()]);
    }

    // ---- conditions

    public function testConditionsAreOfferedWithTheirLog(): void
    {
        $patterns = fn () => array_column($this->listed('events')['resource'], 'pattern');
        $this->assertSame(Conditions::names(), array_values(array_intersect($patterns(), Conditions::names())));
        $this->assertContains('system.role.*', $patterns());

        Schema::drop('agent_activity_ledger');
        $this->assertNotContains(Conditions::FAILING, $patterns());
        $this->assertContains(Conditions::CHANGED, $patterns());
        $this->assertSame(400, $this->send('storeRule', ['event_pattern' => Conditions::FAILING])['http']);
    }

    public function testRuleWithConditions(): void
    {
        $id = $this->send('storeRule', ['name' => 'x', 'event_pattern' => Conditions::REFUSED, 'conditions' => ['count' => '3', 'app_id' => 4]])['id'];
        $rule = fn () => $this->listed('rules')['resource'][0]['conditions'];
        $this->assertEquals(['count' => 3, 'minutes' => 10, 'app_id' => 4], $rule());

        $this->send('updateRule', ['name' => 'y'], $id);
        $this->assertEquals(['count' => 3, 'minutes' => 10, 'app_id' => 4], $rule());
        $this->send('updateRule', ['conditions' => ['minutes' => 20]], $id);
        $this->assertEquals(['count' => 5, 'minutes' => 20], $rule());
        State::save($id, 'app:4', ['fired' => 1, 'seen' => 1]);
        $this->send('updateRule', ['event_pattern' => 'system.role.*'], $id);
        $this->assertNull($rule());
        $this->assertSame([], State::of($id));
    }

    public function testConditionsAreChecked(): void
    {
        foreach ([['count' => 0], ['count' => 'many'], ['minutes' => 61], ['app_id' => 999], 'text'] as $conditions) {
            $answer = $this->send('storeRule', ['event_pattern' => Conditions::REFUSED, 'conditions' => $conditions]);
            $this->assertSame(400, $answer['http'], json_encode($conditions));
        }
        $this->assertSame(400, $this->send('storeRule', ['event_pattern' => Conditions::FAILING, 'conditions' => ['service_id' => 999]])['http']);
        $this->assertSame(0, AlertRule::count());

        // a key that was deleted can still be watched
        DB::table('app_old_key')->insert(['digest' => str_repeat('0', 64), 'app_id' => 999, 'name' => 'Old']);
        $this->assertSame(200, $this->send('storeRule', ['event_pattern' => Conditions::STOPPED_CALLED, 'conditions' => ['app_id' => 999]])['http']);
    }

    public function testRulesForEventsAreAsBefore(): void
    {
        $id = $this->send('storeRule', ['name' => 'Roles', 'event_pattern' => 'system.role.*', 'conditions' => ['count' => 1]])['id'];
        $rule = AlertRule::find($id);

        $this->assertNull($rule->conditions);
        $this->assertNull($this->listed('rules')['resource'][0]['conditions']);
    }

    // ---- ready rules

    public function testReadyRules(): void
    {
        $channel = $this->channel();
        $this->rule(Conditions::CHANGED, ['app_id' => 4])->update(['channel_id' => $channel->id]);

        $first = $this->send('storePresets', ['channel_id' => $channel->id, 'events' => [Conditions::FAILING]]);
        $this->assertSame([[Conditions::FAILING, true]], array_map(fn ($r) => [$r['event_pattern'], $r['created']], $first['resource']));
        $all = $this->send('storePresets', ['channel_id' => $channel->id]);
        $this->assertSame([true, true, false, true, true], array_column($all['resource'], 'created'));
        $this->assertSame([false, false, false, false, false], array_column($this->send('storePresets', ['channel_id' => $channel->id])['resource'], 'created'));
        $this->assertSame(6, AlertRule::count());

        $list = json_decode($this->api->presets(Request::create('/?channel_id=' . $channel->id))->getContent(), true)['resource'];
        $this->assertSame(array_column($all['resource'], 'id'), array_column($list, 'rule_id'));
        $this->assertSame(['count' => 5, 'minutes' => 10], $list[1]['conditions']);

        $this->assertSame(400, $this->send('storePresets', ['channel_id' => 999])['http']);
        $this->assertSame(400, $this->send('storePresets', ['channel_id' => $channel->id, 'events' => ['system.role.*']])['http']);
    }

    // ---- e-mail

    public function testReadyRulesWaitForAnotherRequestOfTheChannel(): void
    {
        $id = $this->channel()->id;
        DB::enableQueryLog();
        $this->send('storePresets', ['channel_id' => $id]);
        $queries = array_column(DB::getQueryLog(), 'query');
        $queries = array_slice($queries, 0, array_search(true, array_map(fn ($q) => str_contains($q, 'from "alert_rules"'), $queries), true));
        $reads = array_values(array_filter($queries, fn ($q) => str_contains($q, 'alert_channels')));
        $this->assertCount(2, $reads, 'read once more, locked, before the rules are looked at');
    }

    public function testNoConditionsBeforeTheMigration(): void
    {
        Schema::drop(State::TABLE);
        $this->assertSame([], Conditions::available());
        $this->assertSame(400, $this->send('storeRule', ['event_pattern' => Conditions::CHANGED])['http']);
    }

    public function testShortenedAddressIsNotStored(): void
    {
        $channel = $this->channel('teams');
        $shown = $this->listed('channels')['resource'][0]['target'];
        $this->assertSame(400, $this->send('updateChannel', ['url' => $shown], $channel->id)['http']);
        $this->assertSame('https://93.184.216.34/hook', $channel->refresh()->config['url']);
    }

    public function testEventPatternMustBeText(): void
    {
        $this->assertSame(400, $this->send('storeRule', ['event_pattern' => ['x']])['http']);
        $rule = $this->rule(Conditions::CHANGED);
        $this->assertSame(400, $this->send('updateRule', ['event_pattern' => ['x']], $rule->id)['http']);
    }

    public function testOneRefusedRecipientDoesNotStopTheOthers(): void
    {
        $mail = $this->mailTo(['gone@example.org']);
        $config = ['recipients' => ['a@example.org', 'gone@example.org', 'b@example.org']];
        $this->assertSame(['gone@example.org'], $mail::send($config, 'T', 'x'));
        $this->assertSame([['a@example.org'], ['b@example.org']], $mail::$got);

        $mail = $this->mailTo(['gone@example.org', 'a@example.org']);
        $this->expectExceptionMessage('The mail server of the email service "mail" did not accept the sender or a recipient.');
        $mail::send(['recipients' => ['a@example.org', 'gone@example.org']], 'T', 'x');
    }

    /** An email service whose mail server refuses these addresses. */
    private function mailTo(array $refused): Mail
    {
        $mail = new class extends Mail {
            public static array $got = [];
            public static array $refused = [];

            protected static function service(array $config): ?Service
            {
                return new class extends Service {
                    public function __construct()
                    {
                    }

                    public function __get($key)
                    {
                        return ['id' => 5, 'name' => 'mail', 'config' => ['username' => 'server@example.org']][$key] ?? null;
                    }
                };
            }

            protected static function mailer(int $id)
            {
                return new class(static::class) {
                    public function __construct(private string $mail)
                    {
                    }

                    public function sendEmail($data, $text = null, $html = null): void
                    {
                        if (array_intersect($data['to'], $this->mail::$refused)) {
                            throw new \Exception('Expected response code "250" but got code "550"', 550);
                        }
                        $this->mail::$got[] = $data['to'];
                    }
                };
            }
        };
        $mail::$got = [];
        $mail::$refused = $refused;

        return $mail;
    }

    public function testAlertIsPassedToTheEmailServiceAsData(): void
    {
        $mail = new class extends Mail {
            public static array $sent = [];

            protected static function service(array $config): ?Service
            {
                $service = new class extends Service {
                    public function __construct()
                    {
                    }

                    public function __get($key)
                    {
                        return ['id' => 8, 'config' => ['parameters' => [['name' => 'from_email', 'value' => 'dreamfactory@example.org']]]][$key] ?? null;
                    }
                };

                return $service;
            }

            protected static function mailer(int $id)
            {
                return new class {
                    public function sendEmail($data, $text = null, $html = null): void
                    {
                        ChannelsAndRulesTest::$mail = [$data, $text, $html];
                    }
                };
            }
        };
        $mail::send(['recipients' => ['a@example.org']], 'The key "{x}" was stopped', 'Text with {lookup}');

        [$data, $text, $html] = self::$mail;
        $this->assertSame(['a@example.org'], $data['to']);
        $this->assertSame('dreamfactory@example.org', $data['from_email']);
        $this->assertSame(['{alert_subject}', '[DreamFactory] The key "{x}" was stopped'], [$data['subject'], $data['alert_subject']]);
        $this->assertSame(['{alert_text}', 'Text with {lookup}', null], [$text, $data['alert_text'], $html]);

        $this->serverAddress('https://api.example.org:8443');
        $mail::send(['recipients' => ['a@example.org']], 'A title', "Line\n");
        $this->assertSame('[DreamFactory api.example.org:8443] A title', self::$mail[0]['alert_subject']);
        $this->assertSame("Line\n\nServer: api.example.org:8443", self::$mail[0]['alert_text']);
    }

    public static array $mail = [];
}
